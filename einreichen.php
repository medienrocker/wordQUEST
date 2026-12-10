<?php
/**
 * wordQUEST – öffentliche Seite "Wortliste einreichen" (WQ-8.1, WQ-8.2).
 *
 * Ohne Anmeldung erreichbar. Drei Wege führen zum selben Ziel: eine Datei
 * hochladen, eine Tabelle einfügen oder ein Foto der Buchseite im Browser
 * erkennen lassen.
 *
 * Nichts davon wird sofort sichtbar. Jede Einreichung landet mit Status "neu"
 * in der Warteschlange und durchläuft genau dieselbe Prüfkette wie ein Upload
 * im Admincenter. Veröffentlicht wird erst durch einen Menschen.
 *
 * Die Seite kennt zwei Betriebsarten:
 *
 *  - **Mit Einmal-Link** (`?e=…`): Der Betreiber hat den Link für eine
 *    E-Mail-Adresse ausgestellt. Er gilt für genau eine angenommene Liste,
 *    siehe api/lib/einladung.php.
 *  - **Ohne Link**: offen für alle, solange der Schalter im Admincenter das
 *    zulässt. Ist er aus, geht Einreichen nur noch mit Einmal-Link.
 */
declare(strict_types=1);

require __DIR__ . '/api/lib/bootstrap.php';
require __DIR__ . '/api/lib/db.php';
require __DIR__ . '/api/lib/wortlisten.php';
require __DIR__ . '/api/lib/import.php';
require __DIR__ . '/api/lib/einreichung.php';
require __DIR__ . '/api/lib/einstellungen.php';
require __DIR__ . '/api/lib/einladung.php';
require __DIR__ . '/api/lib/mail.php';
require __DIR__ . '/api/lib/push.php';

function wq_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Nimmt eine abgeschickte Liste an.
 *
 * Mit Einladung entfällt die Taktbremse je Anschluss: Eine ganze Schule teilt
 * sich oft eine Adresse, und die Berechtigung steckt hier im Link. An ihre
 * Stelle tritt die Grenze abgewiesener Versuche je Einladung.
 *
 * @return array{ok: bool, meldung: string, hinweise: array<int, string>, verbraucht?: bool}
 */
function wq_einreichen_verarbeiten(PDO $pdo, ?array $einladung): array
{
    $nein = static fn(string $meldung): array => ['ok' => false, 'meldung' => $meldung, 'hinweise' => []];
    /* Abgewiesen nach einer echten Prüfung. Nur das zählt bei einer Einladung
       als Fehlversuch, ein leeres Formular oder eine abgelaufene Marke nicht. */
    $abgewiesen = static function (string $meldung) use ($pdo, $einladung, $nein): array {
        if ($einladung) {
            wq_einladung_fehlversuch($pdo, (int) $einladung['id'], $meldung);
        }
        return $nein($meldung);
    };

    $absender  = wq_freitext($_POST['absender']  ?? '', WQ_EINREICHUNG_MAX_NAME);
    $kontakt   = wq_freitext($_POST['kontakt']   ?? '', WQ_EINREICHUNG_MAX_KONTAKT);
    $bemerkung = wq_freitext($_POST['bemerkung'] ?? '', WQ_EINREICHUNG_MAX_BEMERK);
    $titel     = wq_freitext($_POST['titel']     ?? '', WQ_LISTE_MAX_TITEL);
    if ($einladung) {
        // Der Kontakt kommt aus der Einladung, nicht aus dem Formular.
        $kontakt = mb_substr((string) $einladung['email'], 0, WQ_EINREICHUNG_MAX_KONTAKT);
    }

    /* Reihenfolge mit Absicht: Erst das Billige, dann das Teure. Der Honigtopf
       kostet nichts, die Datenbank schon, und das Einlesen einer Tabelle am
       meisten. */
    if (trim((string) ($_POST['webseite'] ?? '')) !== '') {
        // Kein Hinweis, was aufgefallen ist. Ein Bot soll nicht lernen.
        return $nein('Die Einreichung konnte nicht angenommen werden.');
    }
    $marke = wq_formular_marke_pruefen($_POST['marke'] ?? null);
    if (!$marke['ok']) {
        return $nein((string) $marke['fehler']);
    }
    if (!$einladung) {
        $takt = wq_takt_pruefen($pdo);
        if (!$takt['ok']) {
            return $nein((string) $takt['fehler']);
        }
    }

    $datei = $_FILES['liste'] ?? null;
    $hatDatei = is_array($datei) && ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;
    $eingefuegt = trim((string) ($_POST['eingefuegt'] ?? ''));

    $roh = '';
    $quelle = '';
    $tempPfad = null;

    if ($hatDatei && (int) $datei['size'] > WQ_XLSX_MAX_BYTES) {
        return $abgewiesen('Die Datei ist zu groß. Höchstens 2 MB, bei Text höchstens 512 KB.');
    }
    if ($hatDatei) {
        // Gelesen wird der Inhalt, nicht die Endung. Eine .json-Endung
        // sagt nichts darüber aus, was in der Datei steht.
        $roh = (string) file_get_contents($datei['tmp_name'], false, null, 0, WQ_XLSX_MAX_BYTES + 1);
        $quelle = wq_freitext((string) ($datei['name'] ?? ''), 120);
        $tempPfad = (string) $datei['tmp_name'];
        if (!str_starts_with($roh, "PK\x03\x04") && strlen($roh) > WQ_LISTE_MAX_BYTES) {
            return $abgewiesen('Die Datei ist größer als 512 KB.');
        }
    } elseif ($eingefuegt !== '') {
        $roh = mb_substr($eingefuegt, 0, WQ_LISTE_MAX_BYTES);
        $quelle = 'eingefügt';
    }
    if ($roh === '') {
        return $nein('Bitte eine Datei wählen, eine Tabelle einfügen oder ein Foto erkennen lassen.');
    }

    $import = wq_import($roh, $quelle, $titel, $tempPfad);
    if (!$import['ok']) {
        return $abgewiesen((string) $import['fehler']);
    }
    if ($import['daten'] !== null) {
        $roh = (string) json_encode($import['daten'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $pruefung = wq_wortliste_pruefen($roh);
    if (!$pruefung['ok']) {
        return $abgewiesen('Die Liste wurde nicht angenommen: ' . implode(' ', $pruefung['fehler']));
    }

    $speichern = static function () use ($pdo, $roh, $quelle, $pruefung, $absender, $kontakt, $bemerkung, $import, $einladung): int {
        $id = wq_einreichung_speichern($pdo, $roh, $quelle, $pruefung);
        wq_einreichung_begleitung($pdo, $id, [
            'absender'  => $absender,
            'kontakt'   => $kontakt,
            'bemerkung' => $bemerkung,
            'quelle'    => wq_format_name($import['format']),
        ]);
        if ($einladung) {
            $pdo->prepare('UPDATE einreichungen SET einladung_id = :e WHERE id = :id')
                ->execute([':e' => (int) $einladung['id'], ':id' => $id]);
        }
        return $id;
    };

    if ($einladung) {
        $eingeloest = wq_einladung_einloesen($pdo, (int) $einladung['id'], $speichern);
        if (!$eingeloest['ok']) {
            // Inzwischen verbraucht, abgelaufen oder widerrufen. Die Seite
            // zeigt danach den Zustand der Einladung, keine eigene Meldung.
            return ['ok' => false, 'meldung' => '', 'hinweise' => [], 'verbraucht' => true];
        }
        $id = (int) $eingeloest['einreichung_id'];
    } else {
        $id = $speichern();
        wq_takt_merken($pdo);
    }

    /* Benachrichtigung ist Beiwerk. Die Einreichung ist bereits gespeichert,
       und ein stummer Mailserver oder ein stummer Push-Dienst darf weder die
       Rückmeldung verfälschen noch die Seite aufhalten. Scheitert der Versand,
       steht es nur im Protokoll, und der Zähler im Admincenter zeigt die offene
       Einreichung ohnehin. */
    $listentitel = (string) ($pruefung['daten']['title'] ?? '');
    $anzahl = count($pruefung['daten']['words']);
    $kennung = $einladung ? (string) $einladung['kennung'] : '';

    $versand = wq_einreichung_melden($id, $listentitel, $anzahl, wq_offene_einreichungen($pdo), $kennung);
    if (empty($versand['ok']) && wq_smtp_einstellungen() !== null) {
        error_log('wordQUEST: Benachrichtigung nicht verschickt: ' . ($versand['fehler'] ?? '?'));
    }
    if (wq_push_einstellungen() !== null) {
        $push = wq_push_einreichung($id, $listentitel, $anzahl, $kennung);
        if (empty($push['ok'])) {
            error_log('wordQUEST: Push nicht verschickt: ' . ($push['fehler'] ?? '?'));
        }
    }

    return [
        'ok'       => true,
        'meldung'  => 'Vielen Dank. ' . $anzahl . ' Wörter sind angekommen und liegen zur Durchsicht bereit.',
        'hinweise' => $pruefung['hinweise'],
    ];
}

$pdo = wq_db();
wq_einreichung_felder_ergaenzen($pdo);

/* ─── Einmal-Link ───
   Der Schlüssel kommt beim Aufruf aus der Adresse und beim Absenden aus dem
   Formular. Ein Aufruf allein verbraucht nichts: Mailprogramme und
   Virenscanner öffnen Links vorab, das darf die Einladung nicht entwerten. */
$rohSchluessel = $_POST['e'] ?? $_GET['e'] ?? null;
$mitLink = $rohSchluessel !== null && $rohSchluessel !== '';
$schluessel = null;
$einladung = null;
$zustand = '';
if ($mitLink) {
    $schluessel = is_string($rohSchluessel) && preg_match('/^[A-Za-z0-9_-]{' . WQ_EINLADUNG_SCHLUESSEL_LAENGE . '}$/', $rohSchluessel)
        ? $rohSchluessel : null;
    $einladung = $schluessel !== null ? wq_einladung_finden($pdo, $schluessel) : null;
    $zustand = $einladung ? wq_einladung_zustand($einladung) : 'unbekannt';
}
$offenFuerAlle = wq_schalter('einreichen_offen', true);
$istPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

$meldung = '';
$meldungArt = 'fehler';
$hinweise = [];
$geschafft = false;

if ($istPost) {
    if ($mitLink && $zustand !== 'offen') {
        // Nichts verarbeiten. Die Seite zeigt unten, was mit dem Link ist.
    } elseif (!$mitLink && !$offenFuerAlle) {
        $meldung = 'Einreichen geht zurzeit nur mit einem persönlichen Link.';
    } else {
        $ergebnis = wq_einreichen_verarbeiten($pdo, $mitLink ? $einladung : null);
        $meldung = $ergebnis['meldung'];
        $hinweise = $ergebnis['hinweise'];
        if ($ergebnis['ok']) {
            $geschafft = true;
            $meldungArt = 'ok';
        }
        if ($mitLink) {
            // Frisch lesen: Die Einladung kann jetzt genutzt oder gesperrt sein.
            $einladung = wq_einladung_holen($pdo, (int) $einladung['id']);
            $zustand = $einladung ? wq_einladung_zustand($einladung) : 'unbekannt';
        }
    }
} elseif ($mitLink && $zustand === 'offen') {
    wq_einladung_geoeffnet($pdo, (int) $einladung['id']);
}

$zeigeFormular = $mitLink ? ($zustand === 'offen') : $offenFuerAlle;
$marke = $zeigeFormular ? wq_formular_marke() : '';

if (!headers_sent()) {
    if ($mitLink && $zustand === 'unbekannt') {
        http_response_code(404);
    } elseif ($mitLink && !$geschafft && in_array($zustand, ['abgelaufen', 'widerrufen', 'gesperrt'], true)) {
        http_response_code(410);
    }
    if ($mitLink) {
        // Ein persönlicher Link gehört in keinen Suchindex.
        header('X-Robots-Tag: noindex, nofollow');
    }
    /* Eigene Richtlinie, weil die Texterkennung Skript, WebAssembly, einen
       Worker aus einem Blob und die Sprachdaten braucht. Die Richtlinie aus
       der .htaccess wird für genau diese Datei entfernt, denn mehrere
       CSP-Header gelten immer als Schnittmenge und könnten sich sonst nur
       gegenseitig verschärfen. */
    header("Content-Security-Policy: default-src 'none'; "
        . "script-src 'self' 'wasm-unsafe-eval' https://cdn.jsdelivr.net; "
        . "style-src 'self'; "
        . "img-src 'self' blob: data: https://img.bildungssprit.de; "
        . "connect-src 'self' blob: data: https://cdn.jsdelivr.net https://tessdata.projectnaptha.com; "
        . "worker-src blob:; "
        . "form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
}
?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Wortliste einreichen – wordQUEST</title>
<meta name="description" content="Eigene Vokabelliste für wordQUEST einreichen: als Excel, CSV, JSON, eingefügte Tabelle oder Foto einer Buchseite." />
<?php if ($mitLink): ?><meta name="robots" content="noindex, nofollow" />
<?php endif; ?><link rel="icon" href="favicon.ico" />
<link rel="stylesheet" href="einreichen.css" />
</head>
<body>

<header class="kopf">
  <a class="marke" href="index.html">
    <img src="wordQUEST_icon.png" alt="" width="34" height="34" />
    <span>wordQUEST</span>
  </a>
  <a class="zurueck" href="klasse.php">Mit der Klasse üben</a>
  <a class="zurueck" href="index.html">Zur App</a>
</header>

<main>
<?php if ($mitLink && $zustand === 'offen'): ?>
  <h1>Deine Wortliste hochladen</h1>
  <p class="vorspann">
    Schön, dass du eine Liste beisteuerst. Dein persönlicher Link gilt für
    <strong>genau eine Wortliste</strong> und bis zum
    <strong><?= wq_h(wq_zeit_lokal((int) $einladung['laeuft_ab'], 'd.m.Y')) ?></strong>.
    Du brauchst nichts Technisches zu können: Excel, CSV, eine kopierte Tabelle
    oder ein Foto der Buchseite genügen.
  </p>
  <p class="hinweis">
    Ausgestellt für <?= wq_h(wq_einladung_email_maskiert((string) $einladung['email'])) ?>.
    Solange nichts angenommen wurde, kannst du es beliebig oft neu versuchen.
  </p>
<?php elseif ($mitLink): ?>
  <h1>Wortliste hochladen</h1>
<?php else: ?>
  <h1>Eigene Wortliste einreichen</h1>
  <?php if ($offenFuerAlle): ?>
  <p class="vorspann">
    Du unterrichtest und hast eine Vokabelliste, die hier hineingehört? Sehr
    gerne. Du brauchst dafür nichts Technisches zu können: Excel, CSV, eine
    kopierte Tabelle oder ein Foto der Buchseite genügen.
  </p>
  <?php endif; ?>
<?php endif; ?>

  <?php if ($meldung !== ''): ?>
    <p class="meldung <?= $meldungArt === 'ok' ? 'gut' : 'fehler' ?>" role="status"><?= wq_h($meldung) ?></p>
    <?php foreach ($hinweise as $h): ?>
      <p class="meldung hinweis-meldung"><?= wq_h($h) ?></p>
    <?php endforeach; ?>
  <?php endif; ?>

  <?php if ($geschafft): ?>
    <section class="karte gut-karte">
      <h2>Angekommen</h2>
      <p>
        Die Liste liegt jetzt in der Warteschlange und wird von Hand durchgesehen,
        bevor sie in der App erscheint. Das dauert in der Regel ein paar Tage.
        <?php if ($mitLink): ?>
          Dein Link ist damit verbraucht. Für eine weitere Liste brauchst du
          einen neuen.
        <?php else: ?>
          Wenn du eine Kontaktmöglichkeit angegeben hast, gibt es danach Bescheid.
        <?php endif; ?>
      </p>
      <p><a class="knopf" href="index.html">Zurück zur App</a></p>
    </section>
  <?php elseif ($mitLink && $zustand === 'genutzt'): ?>
    <section class="karte gut-karte">
      <h2>Über diesen Link ist schon eine Liste angekommen</h2>
      <p>
        Sie kam am <?= wq_h(wq_zeit_lokal((int) ($einladung['genutzt_am'] ?? 0))) ?> Uhr an
        und liegt zur Durchsicht bereit. Du musst nichts weiter tun.
      </p>
      <p>
        Der Link gilt für genau eine Liste. Für eine weitere bitte bei der
        Person nachfragen, von der du ihn bekommen hast.
      </p>
      <p><a class="knopf" href="index.html">Zur App</a></p>
    </section>
  <?php elseif ($mitLink && $zustand === 'abgelaufen'): ?>
    <section class="karte warn-karte">
      <h2>Dieser Link ist abgelaufen</h2>
      <p>
        Er galt bis zum <?= wq_h(wq_zeit_lokal((int) $einladung['laeuft_ab'])) ?> Uhr.
        Bitte bei der Person, von der du ihn bekommen hast, um einen neuen bitten.
      </p>
    </section>
  <?php elseif ($mitLink && $zustand === 'gesperrt'): ?>
    <section class="karte warn-karte">
      <h2>Dieser Link ist gesperrt</h2>
      <p>
        Es gab zu viele Versuche, die nicht angenommen werden konnten. Das ist
        kein Vorwurf, die Sperre schützt nur den Server. Bitte bei der Person,
        von der du den Link bekommen hast, um einen neuen bitten. Sie sieht
        auch, woran es gelegen hat, und kann helfen.
      </p>
    </section>
  <?php elseif ($mitLink && $zustand === 'widerrufen'): ?>
    <section class="karte warn-karte">
      <h2>Dieser Link gilt nicht mehr</h2>
      <p>
        Er wurde zurückgezogen, vermutlich weil es inzwischen einen neueren
        gibt. Bitte den neuesten Link aus deinen Mails verwenden.
      </p>
    </section>
  <?php elseif ($mitLink && $zustand === 'unbekannt'): ?>
    <section class="karte warn-karte">
      <h2>Dieser Link ist nicht gültig</h2>
      <p>
        Vermutlich ist er beim Kopieren unvollständig geblieben. Bitte den Link
        noch einmal ganz aus der Mail übernehmen, am einfachsten durch
        Antippen statt Abtippen.
      </p>
    </section>
  <?php elseif (!$offenFuerAlle): ?>
    <section class="karte">
      <h2>Einreichen geht zurzeit nur mit einem persönlichen Link</h2>
      <p>
        Wortlisten nehmen wir gerne an. Damit hier kein Spam landet, braucht es
        dafür einen Link, den du von bildungssprit bekommst. Hast du schon
        einen, öffne ihn bitte direkt aus der Mail.
      </p>
      <p>
        Noch keinen? Dann melde dich über
        <a href="https://bildungssprit.de" target="_blank" rel="noopener noreferrer">bildungssprit.de</a>.
      </p>
      <p><a class="knopf" href="index.html">Zurück zur App</a></p>
    </section>
  <?php endif; ?>

<?php if ($zeigeFormular): ?>

  <section class="karte">
    <h2>Was ankommen kann</h2>
    <table class="formate">
      <thead><tr><th>Format</th><th>Hinweis</th></tr></thead>
      <tbody>
        <tr><td><strong>Excel (.xlsx)</strong></td><td>Erstes Tabellenblatt, zwei Spalten</td></tr>
        <tr><td><strong>CSV</strong></td><td>Semikolon, Komma und Tabulator werden alle erkannt</td></tr>
        <tr><td><strong>Eingefügte Tabelle</strong></td><td>Zeilen aus Excel oder Word direkt ins Textfeld kopieren</td></tr>
        <tr><td><strong>Einfache Zeilen</strong></td><td><code>apple - Apfel</code>, eine je Zeile</td></tr>
        <tr><td><strong>Foto</strong></td><td>Bild einer Wortschatzseite, wird im Browser gelesen</td></tr>
        <tr><td><strong>JSON</strong></td><td>Bringt den Titel selbst mit</td></tr>
      </tbody>
    </table>
    <p class="hinweis">
      Erwartet werden zwei Spalten: <strong>englisch</strong> und
      <strong>deutsch</strong>. Eine Kopfzeile mit Bezeichnungen wie
      <code>en</code>, <code>deutsch</code>, <code>emoji</code>,
      <code>kategorie</code> oder <code>beispiel</code> wird erkannt und
      zugeordnet. Ohne Kopfzeile gilt: erste Spalte englisch, zweite deutsch.
      Höchstens 500 Wörter je Liste.
    </p>
    <p class="hinweis">
      Zum Anschauen und Weiterarbeiten:
      <a href="vorlagen/wortliste-vorlage.csv" download>Vorlage als CSV</a> ·
      <a href="vorlagen/wortliste-vorlage.json" download>Vorlage als JSON</a>
    </p>
  </section>

  <?php /* Feste Zieladresse ohne Abfrageteil: Nach dem Absenden steht der
           Schlüssel nicht mehr in der Adresszeile. */ ?>
  <form method="post" action="einreichen.php" enctype="multipart/form-data" class="einreichung">
    <input type="hidden" name="marke" value="<?= wq_h($marke) ?>" />
    <?php if ($mitLink): ?>
      <input type="hidden" name="e" value="<?= wq_h((string) $schluessel) ?>" />
    <?php endif; ?>

    <!-- Honigtopf gegen automatisches Ausfüllen. Für Menschen unsichtbar und
         nicht erreichbar, auch nicht mit der Tastatur oder dem Screenreader. -->
    <div class="honigtopf" aria-hidden="true">
      <label for="webseite">Webseite (bitte frei lassen)</label>
      <input type="text" id="webseite" name="webseite" tabindex="-1" autocomplete="off" />
    </div>

    <section class="karte">
      <h2>1. Wie heißt die Liste?</h2>
      <label for="titel">Titel</label>
      <input type="text" id="titel" name="titel" maxlength="120"
             value="<?= wq_h((string) ($_POST['titel'] ?? '')) ?>"
             placeholder="zum Beispiel: Englisch Klasse 5, Unit 3" />
      <p class="hinweis">
        Bei einer JSON-Datei steht der Titel schon darin, sonst wird er hier
        gebraucht. Am hilfreichsten ist etwas, das Schulbuch und Kapitel nennt.
      </p>
    </section>

    <section class="karte">
      <h2>2. Die Wörter</h2>
      <p class="hinweis">Einer der drei Wege genügt.</p>

      <h3>Datei hochladen</h3>
      <label for="liste">Excel, CSV oder JSON</label>
      <input type="file" id="liste" name="liste"
             accept=".json,.csv,.tsv,.txt,.xlsx,application/json,text/csv" />

      <h3>… oder Tabelle einfügen</h3>
      <label for="eingefuegt">Zwei Spalten, eine Zeile je Wort</label>
      <textarea id="eingefuegt" name="eingefuegt" rows="7"
                placeholder="apple&#9;Apfel&#10;banana&#9;Banane"><?= wq_h((string) ($_POST['eingefuegt'] ?? '')) ?></textarea>
      <p class="hinweis">
        Aus Excel oder Word kopierte Zeilen lassen sich direkt einfügen.
        Erkannt werden Tabulator, Semikolon, Komma und auch „wort - bedeutung“.
      </p>

      <h3>… oder ein Foto der Buchseite</h3>
      <p class="hinweis">
        <strong>Das Foto bleibt auf deinem Gerät.</strong> Es wird nicht
        hochgeladen, die Texterkennung läuft im Browser. Abgeschickt wird nur
        die Tabelle, die du vorher durchsiehst. Gute Ergebnisse gibt es bei
        Fotos, die gerade von oben aufgenommen sind, bei gutem Licht und
        möglichst nur mit der Wortliste im Bild.
      </p>
      <label for="foto-datei">Bild oder Bildschirmfoto</label>
      <input type="file" id="foto-datei" accept="image/*" />
      <canvas id="foto-leinwand" class="foto-leinwand" hidden></canvas>
      <p>
        <button type="button" class="knopf schmal" id="foto-start" disabled>Text im Foto erkennen</button>
      </p>
      <p class="meldung hinweis-meldung" id="foto-stand" role="status" hidden></p>

      <div id="foto-ergebnis" hidden>
        <h3>Erkannte Zeilen durchsehen</h3>
        <p class="hinweis">
          Die Erkennung macht Fehler, das ist normal. Bitte jede Zeile prüfen,
          falsche entfernen und den Rest berichtigen. Was hier steht, landet im
          Textfeld oben und wird abgeschickt.
        </p>
        <div class="tabellen-rahmen">
          <table class="foto-tabelle">
            <thead><tr><th>Englisch</th><th>Deutsch</th><th><span class="sr-only">Zeile entfernen</span></th></tr></thead>
            <tbody id="foto-tabelle"></tbody>
          </table>
        </div>
        <p class="hinweis" id="foto-zaehler"></p>
      </div>
    </section>

    <section class="karte">
      <h2>3. Wer schickt das? (freiwillig)</h2>
      <?php if ($mitLink): ?>
      <p class="hinweis">
        Deine E-Mail-Adresse ist mit dem Link schon bekannt, du musst sie nicht
        noch einmal eintragen. Name und Bemerkung kannst du weglassen.
      </p>
      <label for="absender">Name</label>
      <input type="text" id="absender" name="absender" maxlength="80"
             value="<?= wq_h((string) ($_POST['absender'] ?? '')) ?>" autocomplete="name" />
      <?php else: ?>
      <p class="hinweis">
        Beides kannst du weglassen. Ohne Kontakt gibt es allerdings keine
        Rückmeldung, falls etwas unklar ist.
      </p>
      <label for="absender">Name</label>
      <input type="text" id="absender" name="absender" maxlength="80"
             value="<?= wq_h((string) ($_POST['absender'] ?? '')) ?>" autocomplete="name" />

      <label for="kontakt">E-Mail oder anderer Kontakt</label>
      <input type="text" id="kontakt" name="kontakt" maxlength="120"
             value="<?= wq_h((string) ($_POST['kontakt'] ?? '')) ?>" autocomplete="email" />
      <?php endif; ?>

      <label for="bemerkung">Bemerkung</label>
      <textarea id="bemerkung" name="bemerkung" rows="3" maxlength="500"
                placeholder="Schulbuch, Klassenstufe, Besonderheiten"><?= wq_h((string) ($_POST['bemerkung'] ?? '')) ?></textarea>
    </section>

    <p class="absenden">
      <button type="submit" class="knopf gross">Liste einreichen</button>
    </p>
    <p class="hinweis">
      Nichts wird sofort sichtbar. Jede Einreichung wird von Hand durchgesehen,
      bevor sie in der App erscheint.
    </p>
  </form>

  <section class="karte">
    <h2>Was mit den Angaben passiert</h2>
    <ul>
      <li>Gespeichert werden die Wörter, der Titel und, falls angegeben, Name,
          Kontakt und Bemerkung.</li>
      <li>Fotos werden nie hochgeladen. Sie bleiben auf dem Gerät.</li>
      <li>Die App selbst setzt keine Cookies und legt keine Benutzerkonten an.</li>
      <?php if ($mitLink): ?>
      <li>Zu deinem Link sind deine E-Mail-Adresse und die Zeitpunkte
          gespeichert, zu denen er geöffnet und genutzt wurde. So lässt sich
          nachvollziehen, von wem eine Liste kommt, und es lässt sich helfen,
          wenn etwas nicht klappt. Deine IP-Adresse wird nicht gespeichert.
          Spätestens <?= WQ_EINLADUNG_AUFBEWAHRUNG_TAGE ?> Tage nach der Nutzung
          oder dem Ablauf werden diese Angaben gelöscht.</li>
      <?php else: ?>
      <li>Zum Schutz vor Massensendungen merkt sich der Server für höchstens
          einen Tag eine verschlüsselte Kennung des Anschlusses, aus der sich
          die Adresse nicht zurückrechnen lässt.</li>
      <?php endif; ?>
    </ul>
  </section>
<?php endif; ?>
</main>

<footer class="fuss">
  <a class="fuss-logo" href="https://bildungssprit.de" target="_blank" rel="noopener noreferrer" aria-label="bildungssprit.de">
    <img src="https://img.bildungssprit.de/bildungssprit_logo.png" alt="bildungssprit Logo" loading="lazy" />
  </a>
  <span>
    &copy; 2026 Created by
    <a href="https://bildungssprit.de" target="_blank" rel="noopener noreferrer"><strong>bildungssprit</strong></a>
    | Falk Szyba @medienrocker
  </span>
</footer>

<?php if ($zeigeFormular): ?>
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js"
        integrity="sha384-GJqSu7vueQ9qN0E9yLPb3Wtpd7OrgK8KmYzC8T1IysG1bcvxvIO4qtYR/D3A991F"
        crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script src="ocr.js"></script>
<?php endif; ?>
</body>
</html>
