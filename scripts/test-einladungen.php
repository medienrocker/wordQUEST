<?php
/**
 * wordQUEST – Prüfungen für die Einmal-Links.
 *
 *     php scripts/test-einladungen.php
 *
 * Läuft gegen eine eigene Datenbank im Arbeitsspeicher und fasst die echte
 * nicht an. Das ist ein Netz für die Logik, kein Beleg für den Betrieb: Der
 * steht erst, wenn ein Link auf dem Server einmal wirklich benutzt wurde.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Nur auf der Kommandozeile.');
}

require __DIR__ . '/../api/lib/bootstrap.php';
require __DIR__ . '/../api/lib/wortlisten.php';
require __DIR__ . '/../api/lib/einreichung.php';
require __DIR__ . '/../api/lib/einladung.php';
require __DIR__ . '/../api/lib/auth.php';
require __DIR__ . '/../api/lib/push.php';

$bestanden = 0;
$gescheitert = 0;
function pruefe(string $was, bool $ok): void
{
    global $bestanden, $gescheitert;
    if ($ok) {
        $bestanden++;
        echo "  ok    $was\n";
    } else {
        $gescheitert++;
        echo "  FEHLT $was\n";
    }
}

function frische_db(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    wq_einreichung_felder_ergaenzen($pdo);
    wq_einladung_schema($pdo);
    return $pdo;
}

$liste = '{"title":"Probe","words":[{"en":"apple","de":"Apfel"},{"en":"pear","de":"Birne"}]}';
$geprueft = wq_wortliste_pruefen($liste);
$speichern = static fn(PDO $pdo): callable => static fn(): int => wq_einreichung_speichern($pdo, $liste, 'probe.json', $geprueft);

echo "Ausstellen\n";
$pdo = frische_db();
$a = wq_einladung_anlegen($pdo, 'lehrer@schule.example', 'Fortbildung', 14, 'falk');
pruefe('gültige Adresse wird angenommen', !empty($a['ok']));
pruefe('Schlüssel hat 43 Zeichen aus dem URL-sicheren Alphabet', (bool) preg_match('/^[A-Za-z0-9_-]{43}$/', (string) $a['schluessel']));
$zeile = wq_einladung_holen($pdo, (int) $a['id']);
pruefe('der Schlüssel selbst steht nirgends in der Datenbank',
    !str_contains(json_encode($pdo->query('SELECT * FROM einladungen')->fetchAll()), (string) $a['schluessel']));
pruefe('gespeichert ist sein SHA-256', $zeile['schluessel_hash'] === hash('sha256', (string) $a['schluessel']));
pruefe('die Kennung sind die ersten acht Zeichen', $zeile['kennung'] === substr((string) $a['schluessel'], 0, 8));
pruefe('zwei Einladungen haben verschiedene Schlüssel',
    wq_einladung_anlegen($pdo, 'lehrer@schule.example', '', 14, 'falk')['schluessel'] !== $a['schluessel']);
foreach (['', 'kein-at', 'a@b', "a@b.de\nBcc: x@y.de", 'a b@c.de', '<a@b.de>', str_repeat('a', 200) . '@b.de'] as $falsch) {
    pruefe('abgewiesen: ' . json_encode(mb_substr($falsch, 0, 24)), empty(wq_einladung_anlegen($pdo, $falsch, '', 14, 'falk')['ok']));
}
pruefe('unbekannte Gültigkeit fällt auf den Standard zurück',
    abs(wq_einladung_anlegen($pdo, 'x@y.example', '', 9999, 'falk')['laeuft_ab'] - (time() + WQ_EINLADUNG_TAGE_STANDARD * 86400)) < 5);

echo "Finden und Zustand\n";
pruefe('mit dem Schlüssel gefunden', (wq_einladung_finden($pdo, (string) $a['schluessel'])['id'] ?? 0) === (int) $a['id']);
pruefe('ein veränderter Schlüssel findet nichts', wq_einladung_finden($pdo, strrev((string) $a['schluessel'])) === null);
pruefe('Schlüssel aus einem ganzen Link gelesen',
    wq_einladung_schluessel_lesen('https://wordquest.bildungssprit.de/einreichen.php?e=' . $a['schluessel']) === $a['schluessel']);
pruefe('zu kurzer Schlüssel wird nicht gelesen', wq_einladung_schluessel_lesen('einreichen.php?e=abc') === null);
pruefe('Schlüssel mit Anhängsel wird nicht gelesen', wq_einladung_schluessel_lesen('?e=' . $a['schluessel'] . 'X') === null);
pruefe('frisch ist offen', wq_einladung_zustand($zeile) === 'offen');
pruefe('nach der Frist abgelaufen', wq_einladung_zustand($zeile, (int) $zeile['laeuft_ab'] + 1) === 'abgelaufen');

echo "Öffnen verbraucht nichts\n";
for ($i = 0; $i < 5; $i++) {
    wq_einladung_geoeffnet($pdo, (int) $a['id']);
}
$zeile = wq_einladung_holen($pdo, (int) $a['id']);
pruefe('fünf Aufrufe gezählt', (int) $zeile['geoeffnet'] === 5);
pruefe('und weiterhin offen', wq_einladung_zustand($zeile) === 'offen');

echo "Einlösen\n";
$erst = wq_einladung_einloesen($pdo, (int) $a['id'], $speichern($pdo));
pruefe('erstes Einlösen gelingt', !empty($erst['ok']) && $erst['einreichung_id'] > 0);
$zweit = wq_einladung_einloesen($pdo, (int) $a['id'], $speichern($pdo));
pruefe('zweites Einlösen wird abgewiesen', empty($zweit['ok']));
pruefe('es gibt genau eine Einreichung', (int) $pdo->query('SELECT COUNT(*) FROM einreichungen')->fetchColumn() === 1);
$zeile = wq_einladung_holen($pdo, (int) $a['id']);
pruefe('Zustand ist genutzt, die Einreichung ist verknüpft',
    wq_einladung_zustand($zeile) === 'genutzt' && (int) $zeile['einreichung_id'] === (int) $erst['einreichung_id']);

echo "Halbe Arbeit\n";
$b = wq_einladung_anlegen($pdo, 'b@schule.example', '', 14, 'falk');
$geworfen = false;
try {
    wq_einladung_einloesen($pdo, (int) $b['id'], static function (): int {
        throw new RuntimeException('Platte voll');
    });
} catch (RuntimeException $e) {
    $geworfen = true;
}
pruefe('ein Fehler beim Speichern kommt oben an', $geworfen);
pruefe('die Einladung ist danach nicht verbraucht', wq_einladung_zustand(wq_einladung_holen($pdo, (int) $b['id'])) === 'offen');
pruefe('und lässt sich anschließend normal einlösen', !empty(wq_einladung_einloesen($pdo, (int) $b['id'], $speichern($pdo))['ok']));

echo "Ablauf, Widerruf, Sperre\n";
$c = wq_einladung_anlegen($pdo, 'c@schule.example', '', 14, 'falk');
$pdo->prepare('UPDATE einladungen SET laeuft_ab = :t WHERE id = :id')->execute([':t' => time() - 10, ':id' => $c['id']]);
pruefe('abgelaufen lässt sich nicht einlösen', empty(wq_einladung_einloesen($pdo, (int) $c['id'], $speichern($pdo))['ok']));
$d = wq_einladung_anlegen($pdo, 'd@schule.example', '', 14, 'falk');
pruefe('offen lässt sich widerrufen', !empty(wq_einladung_widerrufen($pdo, (int) $d['id'], 'falk')['ok']));
pruefe('widerrufen lässt sich nicht einlösen', empty(wq_einladung_einloesen($pdo, (int) $d['id'], $speichern($pdo))['ok']));
pruefe('zweimal widerrufen geht nicht', empty(wq_einladung_widerrufen($pdo, (int) $d['id'], 'falk')['ok']));
pruefe('genutzt lässt sich nicht widerrufen', empty(wq_einladung_widerrufen($pdo, (int) $a['id'], 'falk')['ok']));
$e = wq_einladung_anlegen($pdo, 'e@schule.example', '', 14, 'falk');
$gesperrt = false;
for ($i = 1; $i <= WQ_EINLADUNG_MAX_FEHLVERSUCHE; $i++) {
    $gesperrt = wq_einladung_fehlversuch($pdo, (int) $e['id'], 'Versuch ' . $i);
    if ($i === WQ_EINLADUNG_MAX_FEHLVERSUCHE - 1) {
        pruefe('ein Versuch vor der Grenze: noch offen', wq_einladung_zustand(wq_einladung_holen($pdo, (int) $e['id'])) === 'offen');
    }
}
pruefe('an der Grenze gesperrt', $gesperrt && wq_einladung_zustand(wq_einladung_holen($pdo, (int) $e['id'])) === 'gesperrt');
pruefe('gesperrt lässt sich nicht einlösen', empty(wq_einladung_einloesen($pdo, (int) $e['id'], $speichern($pdo))['ok']));

echo "Neu ausstellen\n";
$f = wq_einladung_anlegen($pdo, 'f@schule.example', 'Notiz', 14, 'falk');
$g = wq_einladung_neu_ausstellen($pdo, (int) $f['id'], 14, 'falk');
pruefe('neuer Link für dieselbe Adresse', !empty($g['ok']) && wq_einladung_holen($pdo, (int) $g['id'])['email'] === 'f@schule.example');
pruefe('der alte ist widerrufen', wq_einladung_zustand(wq_einladung_holen($pdo, (int) $f['id'])) === 'widerrufen');
pruefe('der alte Schlüssel nimmt nichts mehr an', empty(wq_einladung_einloesen($pdo, (int) $f['id'], $speichern($pdo))['ok']));

echo "Verlauf und Aufräumen\n";
$arten = array_column(wq_einladung_verlauf($pdo, (int) $e['id']), 'art');
pruefe('Verlauf nennt Ausstellen, Abweisungen und Sperre',
    $arten[0] === 'erstellt' && count(array_keys($arten, 'abgewiesen')) === WQ_EINLADUNG_MAX_FEHLVERSUCHE && end($arten) === 'gesperrt');
$alt = time() - (WQ_EINLADUNG_AUFBEWAHRUNG_TAGE + 1) * 86400;
$pdo->prepare('UPDATE einladungen SET erledigt_am = :t WHERE id = :id')->execute([':t' => $alt, ':id' => $a['id']]);
$vorher = (int) $pdo->query('SELECT COUNT(*) FROM einladungen')->fetchColumn();
pruefe('genau die überfällige Einladung wird gelöscht', wq_einladungen_aufraeumen($pdo) === 1
    && (int) $pdo->query('SELECT COUNT(*) FROM einladungen')->fetchColumn() === $vorher - 1);
pruefe('ihr Verlauf ist mit gelöscht', wq_einladung_verlauf($pdo, (int) $a['id']) === []);
pruefe('die Einreichung dazu bleibt', wq_einreichung_holen($pdo, (int) $erst['einreichung_id']) !== null);

echo "Mailtext und Maskierung\n";
$mailto = wq_einladung_mailto('lehrer+liste@schule.example', 'https://wq.example/einreichen.php?e=' . $a['schluessel'], time() + 86400);
pruefe('mailto beginnt mit der Adresse', str_starts_with($mailto, 'mailto:lehrer%2Bliste@schule.example?subject='));
pruefe('mailto enthält keinen rohen Zeilenumbruch', !preg_match('/[\r\n ]/', $mailto));
pruefe('der Link steht kodiert im Text', str_contains($mailto, rawurlencode('einreichen.php?e=' . $a['schluessel'])));
pruefe('Adresse wird maskiert', wq_einladung_email_maskiert('lehrer@schule.example') === 'l…@schule.example');

echo "Rücksprung nach der Anmeldung\n";
pruefe('Freigabeseite mit Nummer ist erlaubt', wq_weiter_ziel('freigabe.php?id=12') === 'freigabe.php?id=12');
foreach (['https://boese.example/', '//boese.example', 'freigabe.php?id=1&x=//boese.example', '../index.html', 'freigabe.php?id=0', 'listen.php', "freigabe.php?id=1\r\nX: y", ['freigabe.php?id=1']] as $boese) {
    pruefe('abgewiesen: ' . json_encode($boese), wq_weiter_ziel($boese) === '');
}

echo "pushIT\n";
pruefe('https ist erlaubt', wq_push_url_ok('https://push.bildungssprit.de'));
pruefe('http auf dem eigenen Rechner ist erlaubt', wq_push_url_ok('http://127.0.0.1:8198'));
foreach (['http://push.bildungssprit.de', 'javascript:alert(1)', 'ftp://x.example', ''] as $boese) {
    pruefe('abgewiesen: ' . json_encode($boese), !wq_push_url_ok($boese));
}
pruefe('ohne https wird nichts gesendet',
    empty(wq_push_senden(['url' => 'http://push.example', 'topic' => 't', 'token' => 'x'], 'T', 'M')['ok']));

echo "\n$bestanden bestanden, $gescheitert gescheitert\n";
exit($gescheitert === 0 ? 0 : 1);
