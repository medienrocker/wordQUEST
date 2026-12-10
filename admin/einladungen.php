<?php
/**
 * wordQUEST – Einladungen: Einmal-Links für Lehrkräfte ausstellen und
 * nachvollziehen.
 *
 * Der Link wird hier erzeugt und genau einmal angezeigt. Verschickt wird er
 * aus dem eigenen Mailprogramm, nicht vom Server: Eine Mail vom Betreiber
 * kommt an und wird gelesen, eine vom Server landet gern im Spam.
 */
declare(strict_types=1);

define('WQ_ADMIN', true);

require __DIR__ . '/../api/lib/bootstrap.php';
require __DIR__ . '/../api/lib/db.php';
require __DIR__ . '/../api/lib/auth.php';
require __DIR__ . '/../api/lib/wortlisten.php';
require __DIR__ . '/../api/lib/einreichung.php';
require __DIR__ . '/../api/lib/einstellungen.php';
require __DIR__ . '/../api/lib/einladung.php';
require __DIR__ . '/../api/lib/push.php';

$admin = wq_verlange_login();
$pdo = wq_db();
wq_einreichung_felder_ergaenzen($pdo);
wq_einladung_schema($pdo);
wq_einladungen_aufraeumen($pdo);

function wq_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

const WQ_EINLADUNG_ZUSTAND_TEXT = [
    'offen'      => 'offen',
    'genutzt'    => 'genutzt',
    'abgelaufen' => 'abgelaufen',
    'widerrufen' => 'widerrufen',
    'gesperrt'   => 'gesperrt',
];

const WQ_EINLADUNG_EREIGNIS_TEXT = [
    'erstellt'   => 'Ausgestellt',
    'abgewiesen' => 'Versuch abgewiesen',
    'gesperrt'   => 'Gesperrt',
    'genutzt'    => 'Liste angenommen',
    'widerrufen' => 'Widerrufen',
    'ersetzt'    => 'Neu ausgestellt',
];

$meldung = '';
$meldungArt = 'ok';
$gefunden = null;
$gesucht = false;
$zuLoeschen = null;

/* Der frisch erzeugte Schlüssel reist einmal durch die Sitzung, damit nach
   dem Anlegen umgeleitet werden kann. Ohne die Umleitung würde ein Neuladen
   der Seite eine zweite Einladung ausstellen. */
$merkeNeu = static function (array $neu): void {
    $_SESSION['wq_einladung_neu'] = ['id' => (int) $neu['id'], 'schluessel' => (string) $neu['schluessel']];
    wq_umleiten('einladungen.php?neu=1');
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    wq_verlange_csrf();
    $aktion = (string) ($_POST['aktion'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $tage = (int) ($_POST['tage'] ?? WQ_EINLADUNG_TAGE_STANDARD);

    if ($aktion === 'anlegen') {
        $neu = wq_einladung_anlegen($pdo, $_POST['email'] ?? '', (string) ($_POST['notiz'] ?? ''), $tage, $admin['name']);
        if (!empty($neu['ok'])) {
            $merkeNeu($neu);
        }
        $meldung = (string) $neu['fehler'];
        $meldungArt = 'fehler';

    } elseif ($aktion === 'neu-ausstellen') {
        $neu = wq_einladung_neu_ausstellen($pdo, $id, WQ_EINLADUNG_TAGE_STANDARD, $admin['name']);
        if (!empty($neu['ok'])) {
            $merkeNeu($neu);
        }
        $meldung = (string) $neu['fehler'];
        $meldungArt = 'fehler';

    } elseif ($aktion === 'widerrufen') {
        $ergebnis = wq_einladung_widerrufen($pdo, $id, $admin['name']);
        $meldung = !empty($ergebnis['ok'])
            ? 'Die Einladung ist widerrufen. Der Link nimmt ab sofort nichts mehr an.'
            : (string) $ergebnis['fehler'];
        $meldungArt = !empty($ergebnis['ok']) ? 'ok' : 'fehler';

    } elseif ($aktion === 'loeschen') {
        // Zweistufig, weil es im Admincenter keinen Bestätigungsdialog gibt.
        $zuLoeschen = wq_einladung_holen($pdo, $id);

    } elseif ($aktion === 'loeschen-bestaetigt') {
        $eintrag = wq_einladung_holen($pdo, $id);
        if ($eintrag && wq_einladung_zustand($eintrag) === 'offen') {
            $meldung = 'Eine offene Einladung bitte erst widerrufen.';
            $meldungArt = 'fehler';
        } elseif ($eintrag) {
            wq_einladung_loeschen($pdo, $id);
            $meldung = 'Die Einladung und ihr Verlauf sind gelöscht. Eine eingereichte Liste bleibt erhalten.';
        }

    } elseif ($aktion === 'pruefen') {
        $gesucht = true;
        $schluessel = wq_einladung_schluessel_lesen($_POST['link'] ?? '');
        $gefunden = $schluessel !== null ? wq_einladung_finden($pdo, $schluessel) : null;

    } elseif ($aktion === 'oeffentlich-schalten') {
        wq_einstellung_setzen('einreichen_offen', ($_POST['wert'] ?? '') === '1' ? '1' : '0');
        wq_umleiten('einladungen.php');

    } elseif ($aktion === 'push-probe') {
        $probe = wq_push_probe($admin['name']);
        $meldung = !empty($probe['ok'])
            ? 'Die Probe ist bei pushIT angenommen. Sie sollte jetzt auf dem Handy erscheinen.'
            : 'Die Probe ist gescheitert: ' . (string) ($probe['fehler'] ?? 'unbekannter Fehler');
        $meldungArt = !empty($probe['ok']) ? 'ok' : 'fehler';
    }
}

/* Frisch ausgestellter Link, genau einmal anzeigen. */
$neuerLink = null;
if (isset($_GET['neu']) && !empty($_SESSION['wq_einladung_neu'])) {
    $merker = $_SESSION['wq_einladung_neu'];
    unset($_SESSION['wq_einladung_neu']);
    $eintrag = wq_einladung_holen($pdo, (int) ($merker['id'] ?? 0));
    if ($eintrag) {
        $link = wq_einladung_link((string) $merker['schluessel']);
        $neuerLink = [
            'eintrag' => $eintrag,
            'link'    => $link,
            'mailto'  => wq_einladung_mailto((string) $eintrag['email'], $link, (int) $eintrag['laeuft_ab']),
            'mail'    => wq_einladung_mailtext($link, (int) $eintrag['laeuft_ab']),
        ];
    }
}

$verlaufVon = null;
$verlauf = [];
if (isset($_GET['verlauf'])) {
    $verlaufVon = wq_einladung_holen($pdo, (int) $_GET['verlauf']);
    if ($verlaufVon) {
        $verlauf = wq_einladung_verlauf($pdo, (int) $verlaufVon['id']);
    }
}

$einladungen = wq_einladungen_liste($pdo);
$offenFuerAlle = wq_schalter('einreichen_offen', true);
$pushBereit = wq_push_einstellungen() !== null;
$csrf = wq_csrf_token();
$jetzt = time();

require __DIR__ . '/kopf.php';
?>
<h1>Einladungen</h1>

<?php if ($meldung !== ''): ?>
  <p class="meldung <?= $meldungArt === 'fehler' ? 'fehler' : '' ?>" role="status"><?= wq_h($meldung) ?></p>
<?php endif; ?>

<?php if ($neuerLink): ?>
  <section class="karte neu-karte">
    <h2>Der Link für <?= wq_h((string) $neuerLink['eintrag']['email']) ?></h2>
    <p class="hinweis">
      <strong>Er wird nur jetzt angezeigt.</strong> Gespeichert ist allein ein
      Prüfwert, aus dem sich der Link nicht zurückgewinnen lässt. Geht er
      verloren, stellst du unten mit „neu ausstellen“ einen frischen aus.
    </p>
    <label for="neuer-link">Einmal-Link, gültig bis <?= wq_h(wq_zeit_lokal((int) $neuerLink['eintrag']['laeuft_ab'])) ?> Uhr</label>
    <input type="text" id="neuer-link" class="schluessel" readonly value="<?= wq_h($neuerLink['link']) ?>" />
    <p class="aktionsreihe">
      <a class="btn schmal" href="<?= wq_h($neuerLink['mailto']) ?>">Mail an <?= wq_h((string) $neuerLink['eintrag']['email']) ?> schreiben</a>
    </p>
    <p class="hinweis">
      Der Knopf öffnet dein Mailprogramm mit fertigem Text. Öffnet sich
      nichts, kopiere den Text hier:
    </p>
    <label for="neuer-mailtext">Text der Mail</label>
    <textarea id="neuer-mailtext" rows="11" readonly><?= wq_h('Betreff: ' . $neuerLink['mail']['betreff'] . "\n\n" . $neuerLink['mail']['text']) ?></textarea>
  </section>
<?php endif; ?>

<?php if ($zuLoeschen): ?>
  <section class="karte warnung">
    <h2>Einladung wirklich löschen?</h2>
    <p>
      Gelöscht werden die Einladung für <strong><?= wq_h((string) $zuLoeschen['email']) ?></strong>
      (Kennung <code><?= wq_h((string) $zuLoeschen['kennung']) ?></code>) und ihr Verlauf. Danach lässt
      sich nicht mehr nachvollziehen, wer den Link bekommen hat. Eine darüber
      eingereichte Liste bleibt erhalten.
    </p>
    <div class="aktionsreihe">
      <form method="post">
        <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
        <input type="hidden" name="aktion" value="loeschen-bestaetigt" />
        <input type="hidden" name="id" value="<?= (int) $zuLoeschen['id'] ?>" />
        <button type="submit" class="klein gefaehrlich">Ja, löschen</button>
      </form>
      <a class="klein-link" href="einladungen.php">Abbrechen</a>
    </div>
  </section>
<?php endif; ?>

<section class="karte">
  <h2>Einmal-Link ausstellen</h2>
  <p class="hinweis">
    Der Link gilt für genau eine Wortliste. Die Liste landet wie jede andere
    unter <a href="listen.php">Wortlisten</a> und erscheint erst nach deiner
    Freigabe in der App.
  </p>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
    <input type="hidden" name="aktion" value="anlegen" />

    <label for="email">E-Mail-Adresse der Lehrkraft</label>
    <input type="email" id="email" name="email" required maxlength="<?= WQ_EINLADUNG_MAX_EMAIL ?>"
           autocomplete="off" value="<?= $meldungArt === 'fehler' ? wq_h((string) ($_POST['email'] ?? '')) : '' ?>" />

    <label for="notiz">Notiz für dich (freiwillig)</label>
    <input type="text" id="notiz" name="notiz" maxlength="<?= WQ_EINLADUNG_MAX_NOTIZ ?>"
           placeholder="zum Beispiel: Schule, Fortbildung, Anlass"
           value="<?= $meldungArt === 'fehler' ? wq_h((string) ($_POST['notiz'] ?? '')) : '' ?>" />

    <label for="tage">Gültig für</label>
    <select id="tage" name="tage">
      <?php foreach (WQ_EINLADUNG_TAGE_ERLAUBT as $t): ?>
        <option value="<?= $t ?>"<?= $t === WQ_EINLADUNG_TAGE_STANDARD ? ' selected' : '' ?>><?= $t ?> Tage</option>
      <?php endforeach; ?>
    </select>

    <button type="submit" class="btn schmal">Link ausstellen</button>
  </form>
</section>

<?php if ($verlaufVon): ?>
<section class="karte">
  <h2>Verlauf: <?= wq_h((string) $verlaufVon['email']) ?> (Kennung <?= wq_h((string) $verlaufVon['kennung']) ?>)</h2>
  <p class="hinweis">
    Geöffnet: <?= (int) $verlaufVon['geoeffnet'] ?> Mal<?php if (!empty($verlaufVon['zuletzt_geoeffnet'])): ?>,
    zuletzt am <?= wq_h(wq_zeit_lokal((int) $verlaufVon['zuletzt_geoeffnet'])) ?> Uhr<?php endif; ?>.
    Mailprogramme und Virenscanner öffnen Links oft selbst, eine Öffnung heißt
    also nicht sicher, dass ein Mensch geklickt hat.
  </p>
  <table>
    <thead><tr><th>Wann</th><th>Was</th><th>Einzelheiten</th></tr></thead>
    <tbody>
    <?php foreach ($verlauf as $v): ?>
      <tr>
        <td><?= wq_h(wq_zeit_lokal((int) $v['zeitpunkt'])) ?></td>
        <td><?= wq_h(WQ_EINLADUNG_EREIGNIS_TEXT[(string) $v['art']] ?? (string) $v['art']) ?></td>
        <td><?= wq_h((string) ($v['detail'] ?? '')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="aktionsreihe"><a class="klein-link" href="einladungen.php">Verlauf schließen</a></p>
</section>
<?php endif; ?>

<section class="karte">
  <h2>Ausgestellte Links<?= $einladungen ? ' (' . count($einladungen) . ')' : '' ?></h2>
  <?php if (!$einladungen): ?>
    <p class="leer">Noch keine Einladung ausgestellt.</p>
  <?php else: ?>
    <table>
      <thead>
        <tr><th>Kennung</th><th>Für</th><th>Stand</th><th>Ausgestellt</th><th>Gültig bis</th><th class="zahl">Geöffnet</th><th>Aktion</th></tr>
      </thead>
      <tbody>
      <?php foreach ($einladungen as $e): ?>
        <?php $z = wq_einladung_zustand($e, $jetzt); ?>
        <tr>
          <td><code><?= wq_h((string) $e['kennung']) ?></code></td>
          <td>
            <strong><?= wq_h((string) $e['email']) ?></strong>
            <?php if (($e['notiz'] ?? '') !== ''): ?><br /><span class="leer"><?= wq_h((string) $e['notiz']) ?></span><?php endif; ?>
          </td>
          <td>
            <span class="stand stand-<?= wq_h($z) ?>"><?= wq_h(WQ_EINLADUNG_ZUSTAND_TEXT[$z]) ?></span>
            <?php if ($z === 'genutzt'): ?>
              <br /><span class="leer"><?= wq_h(wq_zeit_lokal((int) ($e['genutzt_am'] ?? 0))) ?></span>
              <?php if (!empty($e['einreichung_id'])): ?>
                <br /><a href="freigabe.php?id=<?= (int) $e['einreichung_id'] ?>">Einreichung <?= (int) $e['einreichung_id'] ?></a>
              <?php endif; ?>
            <?php elseif ((int) $e['fehlversuche'] > 0): ?>
              <br /><span class="leer"><?= (int) $e['fehlversuche'] ?> abgewiesen</span>
            <?php endif; ?>
          </td>
          <td><?= wq_h(wq_zeit_lokal((int) $e['erstellt_am'], 'd.m.Y')) ?><br /><span class="leer"><?= wq_h((string) $e['erstellt_von']) ?></span></td>
          <td><?= wq_h(wq_zeit_lokal((int) $e['laeuft_ab'], 'd.m.Y')) ?></td>
          <td class="zahl"><?= (int) $e['geoeffnet'] ?></td>
          <td class="aktionen">
            <a class="klein-link" href="?verlauf=<?= (int) $e['id'] ?>">Verlauf</a>
            <?php if ($z === 'offen'): ?>
              <form method="post">
                <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
                <input type="hidden" name="aktion" value="widerrufen" />
                <input type="hidden" name="id" value="<?= (int) $e['id'] ?>" />
                <button type="submit" class="klein">widerrufen</button>
              </form>
            <?php endif; ?>
            <form method="post">
              <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
              <input type="hidden" name="aktion" value="neu-ausstellen" />
              <input type="hidden" name="id" value="<?= (int) $e['id'] ?>" />
              <button type="submit" class="klein">neu ausstellen</button>
            </form>
            <?php if ($z !== 'offen'): ?>
              <form method="post">
                <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
                <input type="hidden" name="aktion" value="loeschen" />
                <input type="hidden" name="id" value="<?= (int) $e['id'] ?>" />
                <button type="submit" class="klein">löschen …</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="hinweis">
      „Neu ausstellen“ erzeugt einen frischen Link für dieselbe Adresse und
      widerruft einen noch offenen alten. Erledigte Einladungen werden nach
      <?= WQ_EINLADUNG_AUFBEWAHRUNG_TAGE ?> Tagen von selbst gelöscht.
    </p>
  <?php endif; ?>
</section>

<section class="karte">
  <h2>Link prüfen</h2>
  <p class="hinweis">
    Meldet jemand, der Link funktioniere nicht, füge ihn hier ein. Du siehst
    dann, zu welcher Einladung er gehört und in welchem Stand sie ist.
  </p>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
    <input type="hidden" name="aktion" value="pruefen" />
    <label for="link">Link oder Schlüssel</label>
    <input type="text" id="link" name="link" maxlength="400" autocomplete="off" />
    <button type="submit" class="btn schmal">Prüfen</button>
  </form>
  <?php if ($gesucht && $gefunden): ?>
    <?php $z = wq_einladung_zustand($gefunden, $jetzt); ?>
    <p class="meldung" role="status">
      Der Link gehört zur Einladung <code><?= wq_h((string) $gefunden['kennung']) ?></code>
      für <strong><?= wq_h((string) $gefunden['email']) ?></strong>.
      Stand: <strong><?= wq_h(WQ_EINLADUNG_ZUSTAND_TEXT[$z]) ?></strong>,
      gültig bis <?= wq_h(wq_zeit_lokal((int) $gefunden['laeuft_ab'])) ?> Uhr.
      <a href="?verlauf=<?= (int) $gefunden['id'] ?>">Verlauf ansehen</a>
    </p>
  <?php elseif ($gesucht): ?>
    <p class="meldung fehler" role="status">
      Zu diesem Link gibt es keine Einladung. Entweder ist er unvollständig
      kopiert, oder die Einladung wurde bereits gelöscht.
    </p>
  <?php endif; ?>
</section>

<section class="karte">
  <h2>Einstellungen</h2>

  <h3>Wer darf einreichen?</h3>
  <p>
    <?php if ($offenFuerAlle): ?>
      Zurzeit <strong>alle</strong>: Die Seite „Wortliste einreichen“ steht ohne Link offen,
      geschützt durch Honigtopf, Mindestzeit und Taktbremse. Einmal-Links funktionieren zusätzlich.
    <?php else: ?>
      Zurzeit <strong>nur mit Einmal-Link</strong>. Wer die Seite ohne Link öffnet,
      bekommt einen Hinweis statt des Formulars.
    <?php endif; ?>
  </p>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
    <input type="hidden" name="aktion" value="oeffentlich-schalten" />
    <input type="hidden" name="wert" value="<?= $offenFuerAlle ? '0' : '1' ?>" />
    <button type="submit" class="klein">
      <?= $offenFuerAlle ? 'Nur noch mit Einmal-Link annehmen' : 'Wieder für alle öffnen' ?>
    </button>
  </form>

  <h3>Benachrichtigung aufs Handy</h3>
  <?php if ($pushBereit): ?>
    <p>
      pushIT ist eingerichtet. Bei jeder neuen Einreichung kommt eine Nachricht
      mit dem Knopf „Ansehen und freigeben“. Er öffnet die Freigabeseite, dort
      meldest du dich an und gibst frei.
    </p>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
      <input type="hidden" name="aktion" value="push-probe" />
      <button type="submit" class="klein">Probe aufs Handy schicken</button>
    </form>
  <?php else: ?>
    <p class="leer">
      pushIT ist noch nicht eingerichtet. Offene Einreichungen zeigt der Zähler
      neben „Wortlisten“ unabhängig davon. Die Einrichtung steht in der
      Betriebsanleitung zum Deploy.
    </p>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/fuss.php'; ?>
