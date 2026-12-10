<?php
/**
 * wordQUEST – eine Einreichung ansehen und freigeben, gebaut fürs Handy.
 *
 * Hierhin führt der Knopf in der Benachrichtigung. Die Seite zeigt genau eine
 * Einreichung mit allem, was für die Entscheidung nötig ist, und darunter zwei
 * große Knöpfe.
 *
 * Freigegeben wird nur hier, angemeldet und mit der Liste vor Augen. Der Link
 * aus der Benachrichtigung trägt deshalb kein Geheimnis, nur die Nummer: Wer
 * ihn abfängt, landet vor der Anmeldung.
 */
declare(strict_types=1);

define('WQ_ADMIN', true);

require __DIR__ . '/../api/lib/bootstrap.php';
require __DIR__ . '/../api/lib/db.php';
require __DIR__ . '/../api/lib/auth.php';
require __DIR__ . '/../api/lib/wortlisten.php';
require __DIR__ . '/../api/lib/einreichung.php';
require __DIR__ . '/../api/lib/einladung.php';

$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$admin = wq_verlange_login($id > 0 ? 'freigabe.php?id=' . $id : '');
$pdo = wq_db();
wq_einreichung_felder_ergaenzen($pdo);

function wq_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$meldung = '';
$meldungArt = 'ok';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    wq_verlange_csrf();
    $aktion = (string) ($_POST['aktion'] ?? '');
    $vorher = wq_einreichung_holen($pdo, $id);

    if (!$vorher) {
        $meldung = 'Einreichung nicht gefunden.';
        $meldungArt = 'fehler';
    } elseif ($aktion === 'veroeffentlichen') {
        $ergebnis = wq_einreichung_veroeffentlichen($pdo, $id, $admin['name']);
        if (!empty($ergebnis['ok'])) {
            $meldung = 'Freigegeben als ' . $ergebnis['datei'] . '. Die Liste erscheint sofort in der App.';
        } else {
            $meldung = (string) $ergebnis['fehler'];
            $meldungArt = 'fehler';
        }
    } elseif ($aktion === 'ablehnen' && (string) $vorher['status'] === 'neu') {
        wq_einreichung_ablehnen($pdo, $id, $admin['name']);
        $meldung = 'Abgelehnt. Die Einreichung bleibt erhalten und lässt sich unter Wortlisten zurückholen.';
    }
}

$eintrag = $id > 0 ? wq_einreichung_holen($pdo, $id) : null;
$pruefung = $eintrag ? wq_wortliste_pruefen((string) $eintrag['inhalt']) : null;
$einladung = ($eintrag && !empty($eintrag['einladung_id']))
    ? wq_einladung_holen($pdo, (int) $eintrag['einladung_id'])
    : null;
$woerter = $pruefung['daten']['words'] ?? [];
$csrf = wq_csrf_token();

/* Eingangszeit steht als UTC-Text in der Tabelle, angezeigt wird Ortszeit. */
$eingang = $eintrag ? strtotime((string) $eintrag['eingereicht_am'] . ' UTC') : false;

require __DIR__ . '/kopf.php';
?>
<h1>Freigabe</h1>

<?php if ($meldung !== ''): ?>
  <p class="meldung <?= $meldungArt === 'fehler' ? 'fehler' : '' ?>" role="status"><?= wq_h($meldung) ?></p>
<?php endif; ?>

<?php if (!$eintrag): ?>
  <section class="karte">
    <p>Diese Einreichung gibt es nicht.</p>
    <p class="aktionsreihe"><a class="klein-link" href="listen.php">Zu den Wortlisten</a></p>
  </section>
<?php else: ?>
  <section class="karte">
    <h2><?= wq_h((string) ($eintrag['titel'] ?? '') ?: 'ohne Titel') ?></h2>
    <dl class="begleitung">
      <dt>Umfang</dt>
      <dd><?= (int) $eintrag['anzahl_woerter'] ?> Wörter, Einreichung Nummer <?= (int) $eintrag['id'] ?></dd>
      <dt>Eingegangen</dt>
      <dd><?= $eingang ? wq_h(wq_zeit_lokal($eingang)) . ' Uhr' : wq_h((string) $eintrag['eingereicht_am']) ?><?php
          if (($eintrag['quelle'] ?? '') !== ''): ?>, als <?= wq_h((string) $eintrag['quelle']) ?><?php endif; ?></dd>
      <?php if ($einladung): ?>
        <dt>Über Einmal-Link</dt>
        <dd>
          <?= wq_h((string) $einladung['email']) ?>, Kennung <code><?= wq_h((string) $einladung['kennung']) ?></code><?php
          if (($einladung['notiz'] ?? '') !== ''): ?>, <?= wq_h((string) $einladung['notiz']) ?><?php endif; ?>
        </dd>
      <?php elseif (!empty($eintrag['einladung_id'])): ?>
        <dt>Über Einmal-Link</dt>
        <dd>Die Einladung dazu ist inzwischen gelöscht.</dd>
      <?php else: ?>
        <dt>Herkunft</dt>
        <dd>Ohne Einmal-Link, über die offene Seite oder das Admincenter.</dd>
      <?php endif; ?>
      <?php /* Alles Folgende ist Freitext von außen und wird escaped ausgegeben. */ ?>
      <?php if (($eintrag['absender'] ?? '') !== ''): ?>
        <dt>Name</dt><dd><?= wq_h((string) $eintrag['absender']) ?></dd>
      <?php endif; ?>
      <?php if (!$einladung && ($eintrag['kontakt'] ?? '') !== ''): ?>
        <dt>Kontakt</dt><dd><?= wq_h((string) $eintrag['kontakt']) ?></dd>
      <?php endif; ?>
      <?php if (($eintrag['bemerkung'] ?? '') !== ''): ?>
        <dt>Bemerkung</dt><dd><?= nl2br(wq_h((string) $eintrag['bemerkung'])) ?></dd>
      <?php endif; ?>
    </dl>

    <?php if ($meldung !== '' && $meldungArt === 'ok'): ?>
      <?php /* Die Meldung oben sagt schon, was gerade geschehen ist. */ ?>
    <?php elseif ((string) $eintrag['status'] === 'veroeffentlicht'): ?>
      <p class="meldung" role="status">
        Bereits freigegeben<?php if (($eintrag['bearbeitet_von'] ?? '') !== ''): ?> von <?= wq_h((string) $eintrag['bearbeitet_von']) ?><?php endif; ?>,
        als <?= wq_h((string) ($eintrag['zieldatei'] ?? '')) ?>.
      </p>
    <?php elseif ((string) $eintrag['status'] === 'abgelehnt'): ?>
      <p class="meldung hinweis-meldung" role="status">
        Abgelehnt<?php if (($eintrag['bearbeitet_von'] ?? '') !== ''): ?> von <?= wq_h((string) $eintrag['bearbeitet_von']) ?><?php endif; ?>.
        Zurückholen geht unter Wortlisten.
      </p>
    <?php elseif (!$pruefung['ok']): ?>
      <?php foreach ($pruefung['fehler'] as $f): ?>
        <p class="meldung fehler"><?= wq_h($f) ?></p>
      <?php endforeach; ?>
    <?php else: ?>
      <?php foreach ($pruefung['hinweise'] as $h): ?>
        <p class="meldung hinweis-meldung"><?= wq_h($h) ?></p>
      <?php endforeach; ?>
      <div class="freigabe-knoepfe">
        <form method="post">
          <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
          <input type="hidden" name="id" value="<?= (int) $eintrag['id'] ?>" />
          <input type="hidden" name="aktion" value="veroeffentlichen" />
          <button type="submit" class="btn">Freigeben</button>
        </form>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= wq_h($csrf) ?>" />
          <input type="hidden" name="id" value="<?= (int) $eintrag['id'] ?>" />
          <input type="hidden" name="aktion" value="ablehnen" />
          <button type="submit" class="btn zweitrangig">Ablehnen</button>
        </form>
      </div>
      <p class="hinweis">
        Freigeben veröffentlicht die Liste sofort. Ablehnen löscht nichts, die
        Einreichung lässt sich zurückholen. Erst die Wörter unten durchsehen.
      </p>
    <?php endif; ?>
  </section>

  <?php if ($woerter): ?>
  <section class="karte">
    <h2>Alle <?= count($woerter) ?> Wörter</h2>
    <table>
      <thead><tr><th>Englisch</th><th>Deutsch</th><th>Bild</th></tr></thead>
      <tbody>
      <?php foreach ($woerter as $w): ?>
        <tr>
          <td><?= wq_h($w['en']) ?></td>
          <td><?= wq_h($w['de']) ?></td>
          <td><?= isset($w['emoji']) ? wq_h($w['emoji']) : (isset($w['img']) ? 'Bild' : '–') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <?php endif; ?>

  <p class="aktionsreihe"><a class="klein-link" href="listen.php">Alle Einreichungen</a></p>
<?php endif; ?>
<?php require __DIR__ . '/fuss.php'; ?>
