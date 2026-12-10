<?php
/**
 * wordQUEST – Einladungen: persönliche Einmal-Links zum Hochladen einer Liste.
 *
 * Der Betreiber stellt im Admincenter einen Link für eine E-Mail-Adresse aus
 * und verschickt ihn selbst. Über den Link lässt sich genau eine Wortliste
 * hochladen. Sie landet wie jede andere Einreichung in der Warteschlange und
 * wird erst durch die Freigabe sichtbar.
 *
 * Die Absicherung in Stichworten, Begründung in docs/SECURITY.md:
 *
 *  - Der Schlüssel im Link sind 32 Zufallsbytes. Gespeichert wird nur sein
 *    SHA-256, dazu die ersten acht Zeichen als sichtbare Kennung. Wer die
 *    Datenbank oder eine Sicherung liest, hält damit keinen nutzbaren Link.
 *  - Ein Aufruf verbraucht nichts. Mailprogramme und Virenscanner rufen Links
 *    vorab auf, das darf die Einladung nicht entwerten. Verbraucht wird erst
 *    mit einer angenommenen Liste.
 *  - Verbrauch und Speichern laufen in einer Transaktion. Zwei gleichzeitige
 *    Absendungen ergeben genau eine Einreichung.
 *  - Jede Einladung läuft ab, lässt sich widerrufen und sperrt sich nach zu
 *    vielen abgewiesenen Versuchen selbst.
 *  - Gespeichert werden E-Mail-Adresse, Zeitpunkte und Zähler, keine
 *    IP-Adresse. Erledigte Einladungen werden nach 180 Tagen gelöscht.
 */
declare(strict_types=1);

const WQ_EINLADUNG_TAGE_STANDARD   = 14;
const WQ_EINLADUNG_TAGE_ERLAUBT    = [3, 7, 14, 30];
const WQ_EINLADUNG_MAX_OFFEN       = 200;
const WQ_EINLADUNG_MAX_FEHLVERSUCHE = 10;
const WQ_EINLADUNG_AUFBEWAHRUNG_TAGE = 180;
const WQ_EINLADUNG_MAX_EMAIL       = 190;
const WQ_EINLADUNG_MAX_NOTIZ       = 120;
const WQ_EINLADUNG_SCHLUESSEL_LAENGE = 43;   // 32 Bytes in Base64 ohne Füllzeichen
const WQ_EINLADUNG_ZEITZONE        = 'Europe/Berlin';

function wq_einladung_schema(PDO $pdo): void
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS einladungen (
            id                INTEGER PRIMARY KEY AUTOINCREMENT,
            kennung           TEXT    NOT NULL,
            schluessel_hash   TEXT    NOT NULL UNIQUE,
            email             TEXT    NOT NULL,
            notiz             TEXT,
            status            TEXT    NOT NULL DEFAULT "offen",
            erstellt_am       INTEGER NOT NULL,
            erstellt_von      TEXT    NOT NULL,
            laeuft_ab         INTEGER NOT NULL,
            geoeffnet         INTEGER NOT NULL DEFAULT 0,
            zuletzt_geoeffnet INTEGER,
            fehlversuche      INTEGER NOT NULL DEFAULT 0,
            genutzt_am        INTEGER,
            erledigt_am       INTEGER,
            einreichung_id    INTEGER
        )
    ');
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS einladung_ereignisse (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            einladung_id INTEGER NOT NULL,
            zeitpunkt    INTEGER NOT NULL,
            art          TEXT    NOT NULL,
            detail       TEXT
        )
    ');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_einladung_ereignis ON einladung_ereignisse (einladung_id)');
}

/** Feste Adresse des Auftritts. Nie aus der Anfrage abgeleitet, siehe config.php. */
function wq_basis_url(): string
{
    $config = wq_config();
    return rtrim((string) ($config['basis_url'] ?? ''), '/');
}

function wq_einladung_link(string $schluessel): string
{
    return wq_basis_url() . '/einreichen.php?e=' . $schluessel;
}

/** Zeitpunkt in Ortszeit, für Menschen lesbar. */
function wq_zeit_lokal(?int $zeitpunkt, string $format = 'd.m.Y, H:i'): string
{
    if ($zeitpunkt === null || $zeitpunkt <= 0) {
        return '';
    }
    $zeit = (new DateTimeImmutable('@' . $zeitpunkt))->setTimezone(new DateTimeZone(WQ_EINLADUNG_ZEITZONE));
    return $zeit->format($format);
}

function wq_einladung_schluessel_neu(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function wq_einladung_hash(string $schluessel): string
{
    return hash('sha256', $schluessel);
}

/**
 * Holt den Schlüssel aus einer Eingabe. Angenommen wird der blanke Schlüssel
 * oder ein ganzer Link, damit sich im Admincenter ein Link aus einer Mail
 * einfügen lässt.
 */
function wq_einladung_schluessel_lesen($eingabe): ?string
{
    if (!is_string($eingabe)) {
        return null;
    }
    $eingabe = trim($eingabe);
    if (strlen($eingabe) > 400) {
        return null;
    }
    $n = WQ_EINLADUNG_SCHLUESSEL_LAENGE;
    if (preg_match('/^[A-Za-z0-9_-]{' . $n . '}$/', $eingabe)) {
        return $eingabe;
    }
    if (preg_match('/[?&]e=([A-Za-z0-9_-]{' . $n . '})(?![A-Za-z0-9_-])/', $eingabe, $treffer)) {
        return $treffer[1];
    }
    return null;
}

/** Gibt die geprüfte Adresse zurück oder null. */
function wq_einladung_email_pruefen($eingabe): ?string
{
    if (!is_string($eingabe)) {
        return null;
    }
    $email = trim($eingabe);
    if ($email === '' || strlen($email) > WQ_EINLADUNG_MAX_EMAIL || preg_match('/[\x00-\x20\x7F<>"\\\\]/', $email)) {
        return null;
    }
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
}

/** Zeigt von einer Adresse nur so viel, dass ihre Besitzerin sie wiedererkennt. */
function wq_einladung_email_maskiert(string $email): string
{
    $teile = explode('@', $email, 2);
    if (count($teile) !== 2) {
        return '…';
    }
    return mb_substr($teile[0], 0, 1) . '…@' . $teile[1];
}

function wq_einladung_ereignis(PDO $pdo, int $id, string $art, string $detail = ''): void
{
    $pdo->prepare('INSERT INTO einladung_ereignisse (einladung_id, zeitpunkt, art, detail) VALUES (:e, :z, :a, :d)')
        ->execute([':e' => $id, ':z' => time(), ':a' => $art, ':d' => $detail !== '' ? mb_substr($detail, 0, 300) : null]);
}

/**
 * Stellt eine Einladung aus.
 *
 * Der Schlüssel steht nur in der Rückgabe. Danach kennt ihn der Server nicht
 * mehr, gespeichert ist allein sein Hash.
 *
 * @return array{ok: bool, fehler?: string, id?: int, schluessel?: string, kennung?: string, laeuft_ab?: int}
 */
function wq_einladung_anlegen(PDO $pdo, $email, string $notiz, int $tage, string $von): array
{
    wq_einladung_schema($pdo);

    $adresse = wq_einladung_email_pruefen($email);
    if ($adresse === null) {
        return ['ok' => false, 'fehler' => 'Bitte eine gültige E-Mail-Adresse eintragen.'];
    }
    if (!in_array($tage, WQ_EINLADUNG_TAGE_ERLAUBT, true)) {
        $tage = WQ_EINLADUNG_TAGE_STANDARD;
    }
    $jetzt = time();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM einladungen WHERE status = "offen" AND laeuft_ab > :t');
    $stmt->execute([':t' => $jetzt]);
    if ((int) $stmt->fetchColumn() >= WQ_EINLADUNG_MAX_OFFEN) {
        return ['ok' => false, 'fehler' => 'Es sind bereits ' . WQ_EINLADUNG_MAX_OFFEN . ' Einladungen offen. Bitte erst alte widerrufen.'];
    }

    $notiz = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $notiz));
    $schluessel = wq_einladung_schluessel_neu();
    $kennung = substr($schluessel, 0, 8);
    $laeuftAb = $jetzt + $tage * 86400;

    $pdo->prepare('
        INSERT INTO einladungen (kennung, schluessel_hash, email, notiz, status, erstellt_am, erstellt_von, laeuft_ab)
        VALUES (:k, :h, :e, :n, "offen", :t, :v, :a)
    ')->execute([
        ':k' => $kennung,
        ':h' => wq_einladung_hash($schluessel),
        ':e' => $adresse,
        ':n' => $notiz !== '' ? mb_substr($notiz, 0, WQ_EINLADUNG_MAX_NOTIZ) : null,
        ':t' => $jetzt,
        ':v' => mb_substr($von, 0, 60),
        ':a' => $laeuftAb,
    ]);
    $id = (int) $pdo->lastInsertId();
    wq_einladung_ereignis($pdo, $id, 'erstellt', 'von ' . $von . ', gültig ' . $tage . ' Tage');

    return ['ok' => true, 'id' => $id, 'schluessel' => $schluessel, 'kennung' => $kennung, 'laeuft_ab' => $laeuftAb];
}

function wq_einladung_finden(PDO $pdo, string $schluessel): ?array
{
    wq_einladung_schema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM einladungen WHERE schluessel_hash = :h LIMIT 1');
    $stmt->execute([':h' => wq_einladung_hash($schluessel)]);
    $zeile = $stmt->fetch();
    return $zeile ?: null;
}

function wq_einladung_holen(PDO $pdo, int $id): ?array
{
    wq_einladung_schema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM einladungen WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $zeile = $stmt->fetch();
    return $zeile ?: null;
}

/**
 * Zustand einer Einladung. "abgelaufen" steht nicht in der Datenbank, es
 * ergibt sich aus der Uhr.
 *
 * @return 'offen'|'abgelaufen'|'genutzt'|'widerrufen'|'gesperrt'
 */
function wq_einladung_zustand(array $einladung, ?int $jetzt = null): string
{
    $status = (string) $einladung['status'];
    if ($status === 'offen' && (int) $einladung['laeuft_ab'] <= ($jetzt ?? time())) {
        return 'abgelaufen';
    }
    return in_array($status, ['offen', 'genutzt', 'widerrufen', 'gesperrt'], true) ? $status : 'widerrufen';
}

/** Zählt einen Aufruf. Verbraucht nichts. */
function wq_einladung_geoeffnet(PDO $pdo, int $id): void
{
    $pdo->prepare('UPDATE einladungen SET geoeffnet = geoeffnet + 1, zuletzt_geoeffnet = :t WHERE id = :id')
        ->execute([':t' => time(), ':id' => $id]);
}

/**
 * Vermerkt einen abgewiesenen Versuch und sperrt die Einladung, wenn es zu
 * viele werden. Ohne diese Grenze könnte, wer einen Link hält, die teure
 * Importprüfung beliebig oft anstoßen.
 *
 * @return bool true, wenn die Einladung dadurch gesperrt wurde
 */
function wq_einladung_fehlversuch(PDO $pdo, int $id, string $grund): bool
{
    $pdo->prepare('UPDATE einladungen SET fehlversuche = fehlversuche + 1 WHERE id = :id')
        ->execute([':id' => $id]);
    wq_einladung_ereignis($pdo, $id, 'abgewiesen', $grund);

    $stmt = $pdo->prepare('
        UPDATE einladungen SET status = "gesperrt", erledigt_am = :t
        WHERE id = :id AND status = "offen" AND fehlversuche >= :max
    ');
    $stmt->execute([':t' => time(), ':id' => $id, ':max' => WQ_EINLADUNG_MAX_FEHLVERSUCHE]);
    if ($stmt->rowCount() === 1) {
        wq_einladung_ereignis($pdo, $id, 'gesperrt', 'nach ' . WQ_EINLADUNG_MAX_FEHLVERSUCHE . ' abgewiesenen Versuchen');
        return true;
    }
    return false;
}

/**
 * Löst eine Einladung ein und speichert dabei die Einreichung.
 *
 * Beides in einer Transaktion: Scheitert das Speichern, ist die Einladung
 * nicht verbraucht. Und weil die Bedingung im UPDATE selbst steht, gewinnt von
 * zwei gleichzeitigen Absendungen genau eine.
 *
 * @param callable(): int $speichern liefert die Nummer der Einreichung
 * @return array{ok: bool, einreichung_id?: int}
 */
function wq_einladung_einloesen(PDO $pdo, int $id, callable $speichern): array
{
    $jetzt = time();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('
            UPDATE einladungen SET status = "genutzt", genutzt_am = :t, erledigt_am = :t
            WHERE id = :id AND status = "offen" AND laeuft_ab > :t
        ');
        $stmt->execute([':t' => $jetzt, ':id' => $id]);
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false];
        }
        $einreichung = (int) $speichern();
        $pdo->prepare('UPDATE einladungen SET einreichung_id = :e WHERE id = :id')
            ->execute([':e' => $einreichung, ':id' => $id]);
        wq_einladung_ereignis($pdo, $id, 'genutzt', 'Einreichung Nummer ' . $einreichung);
        $pdo->commit();
        return ['ok' => true, 'einreichung_id' => $einreichung];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** @return array{ok: bool, fehler?: string} */
function wq_einladung_widerrufen(PDO $pdo, int $id, string $von): array
{
    wq_einladung_schema($pdo);
    $stmt = $pdo->prepare('UPDATE einladungen SET status = "widerrufen", erledigt_am = :t WHERE id = :id AND status = "offen"');
    $stmt->execute([':t' => time(), ':id' => $id]);
    if ($stmt->rowCount() !== 1) {
        return ['ok' => false, 'fehler' => 'Diese Einladung ist nicht mehr offen.'];
    }
    wq_einladung_ereignis($pdo, $id, 'widerrufen', 'von ' . $von);
    return ['ok' => true];
}

/**
 * Stellt für dieselbe Adresse einen neuen Link aus. Ein noch offener alter
 * wird dabei widerrufen, damit nie zwei gültige Links für einen Vorgang
 * unterwegs sind.
 *
 * @return array{ok: bool, fehler?: string, id?: int, schluessel?: string, kennung?: string, laeuft_ab?: int}
 */
function wq_einladung_neu_ausstellen(PDO $pdo, int $id, int $tage, string $von): array
{
    $alt = wq_einladung_holen($pdo, $id);
    if (!$alt) {
        return ['ok' => false, 'fehler' => 'Einladung nicht gefunden.'];
    }
    if ((string) $alt['status'] === 'offen') {
        wq_einladung_widerrufen($pdo, $id, $von);
    }
    $neu = wq_einladung_anlegen($pdo, (string) $alt['email'], (string) ($alt['notiz'] ?? ''), $tage, $von);
    if (!empty($neu['ok'])) {
        wq_einladung_ereignis($pdo, $id, 'ersetzt', 'durch ' . $neu['kennung']);
    }
    return $neu;
}

/** Löscht eine Einladung samt Verlauf. Die Einreichung selbst bleibt. */
function wq_einladung_loeschen(PDO $pdo, int $id): void
{
    wq_einladung_schema($pdo);
    $pdo->prepare('DELETE FROM einladung_ereignisse WHERE einladung_id = :id')->execute([':id' => $id]);
    $pdo->prepare('DELETE FROM einladungen WHERE id = :id')->execute([':id' => $id]);
}

/**
 * Löscht, was seinen Zweck erfüllt hat. Adressen von Lehrkräften sollen nicht
 * länger liegen, als sich ein Vorgang sinnvoll nachvollziehen lässt.
 */
function wq_einladungen_aufraeumen(PDO $pdo): int
{
    wq_einladung_schema($pdo);
    $grenze = time() - WQ_EINLADUNG_AUFBEWAHRUNG_TAGE * 86400;
    $stmt = $pdo->prepare('
        SELECT id FROM einladungen
        WHERE (status != "offen" AND COALESCE(erledigt_am, erstellt_am) < :g)
           OR (status = "offen" AND laeuft_ab < :g)
    ');
    /* Ausdrücklich als Zahl binden. Über execute() käme die Grenze als Text
       an, und SQLite vergleicht einen Ausdruck wie COALESCE(…) dann nicht
       nach Wert: Jede Zahl gilt als kleiner als jeder Text, und es würde
       alles Erledigte sofort gelöscht. Aufgefallen im Test. */
    $stmt->bindValue(':g', $grenze, PDO::PARAM_INT);
    $stmt->execute();
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $id) {
        wq_einladung_loeschen($pdo, $id);
    }
    return count($ids);
}

/** @return list<array<string, mixed>> */
function wq_einladungen_liste(PDO $pdo, int $grenze = 300): array
{
    wq_einladung_schema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM einladungen ORDER BY id DESC LIMIT :n');
    $stmt->bindValue(':n', $grenze, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/** @return list<array<string, mixed>> */
function wq_einladung_verlauf(PDO $pdo, int $id): array
{
    wq_einladung_schema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM einladung_ereignisse WHERE einladung_id = :id ORDER BY id ASC');
    $stmt->execute([':id' => $id]);
    return $stmt->fetchAll();
}

/** Betreff und Text der Mail, mit der der Betreiber den Link verschickt. */
function wq_einladung_mailtext(string $link, int $laeuftAb): array
{
    $betreff = 'Dein Link zum Hochladen einer Wortliste für wordQUEST';
    $text = "Hallo,\n\n"
          . "über diesen persönlichen Link kannst du eine Wortliste für wordQUEST hochladen:\n\n"
          . $link . "\n\n"
          . 'Der Link gilt für genau eine Liste und bis zum ' . wq_zeit_lokal($laeuftAb, 'd.m.Y') . ". "
          . "Möglich sind Excel, CSV, eine eingefügte Tabelle oder ein Foto der Buchseite. "
          . "Die Liste wird durchgesehen, bevor sie in der App erscheint.\n\n"
          . "Bitte gib den Link nicht weiter. Er ist mit deiner E-Mail-Adresse verknüpft.\n\n"
          . "Viele Grüße\n";
    return ['betreff' => $betreff, 'text' => $text];
}

/** Fertiger mailto-Link. Das Admincenter kommt ohne JavaScript aus. */
function wq_einladung_mailto(string $email, string $link, int $laeuftAb): string
{
    $mail = wq_einladung_mailtext($link, $laeuftAb);
    return 'mailto:' . str_replace('%40', '@', rawurlencode($email))
         . '?subject=' . rawurlencode($mail['betreff'])
         . '&body=' . rawurlencode(str_replace("\n", "\r\n", $mail['text']));
}
