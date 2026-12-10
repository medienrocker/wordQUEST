<?php
/**
 * wordQUEST – Benachrichtigung aufs Handy über pushIT.
 *
 * pushIT ist der eigene ntfy-Server unter push.bildungssprit.de. Gesendet wird
 * nach dessen Regeln (pushIT, docs/INTEGRATION.md): POST an die Wurzel, JSON,
 * Token nur im Header, nur https.
 *
 * Der Knopf in der Nachricht ist eine Aktion vom Typ `view`. Er öffnet die
 * Freigabeseite im Browser, mehr nicht. Bewusst **keine** Aktion vom Typ
 * `http`: Die würde vom Handy aus ohne Anmeldung und ohne einen Blick auf den
 * Inhalt veröffentlichen. Freigegeben wird erst auf der Seite, hinter der
 * Anmeldung, mit der Liste vor Augen. Deshalb steht im Link auch kein
 * Geheimnis, nur die Nummer der Einreichung.
 *
 * Zugangsdaten liegen außerhalb des Docroots in `private/pushit.php`:
 *
 *     <?php return ['url' => 'https://push.bildungssprit.de', 'topic' => '…', 'token' => 'tk_…'];
 *
 * Wie mail.php gilt: **Der Versand darf nie etwas kaputt machen.** Jede
 * Funktion gibt ein Ergebnis zurück und wirft nichts nach oben.
 */
declare(strict_types=1);

const WQ_PUSH_TITEL_MAX_BYTES = 1000;
const WQ_PUSH_TEXT_MAX_BYTES  = 4000;
const WQ_PUSH_TIMEOUT         = 6;

/** Einstellungen oder null, wenn pushIT nicht eingerichtet ist. */
function wq_push_einstellungen(): ?array
{
    $config = wq_config();
    $pfad = rtrim((string) $config['data_dir'], '/') . '/pushit.php';
    if (!is_file($pfad)) {
        return null;
    }
    try {
        $push = require $pfad;
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($push)) {
        return null;
    }
    foreach (['url', 'topic', 'token'] as $pflicht) {
        if (empty($push[$pflicht]) || !is_string($push[$pflicht])) {
            return null;
        }
    }
    return $push;
}

/** Nur https. Für lokale Tests zusätzlich http auf dem eigenen Rechner. */
function wq_push_url_ok(string $url): bool
{
    $teile = parse_url($url);
    $schema = $teile['scheme'] ?? '';
    $host = $teile['host'] ?? '';
    if ($schema === 'https' && $host !== '') {
        return true;
    }
    return $schema === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true);
}

/**
 * Sendet eine Nachricht.
 *
 * @param array<int, array{label: string, url: string}> $knoepfe Knöpfe, die eine Adresse im Browser öffnen
 * @return array{ok: bool, fehler?: string, id?: string}
 */
function wq_push_senden(array $push, string $titel, string $text, int $prioritaet = 3, ?string $klick = null, array $knoepfe = [], ?string $folge = null): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'fehler' => 'Die PHP-Erweiterung curl fehlt.'];
    }
    $url = rtrim((string) $push['url'], '/');
    if (!wq_push_url_ok($url)) {
        return ['ok' => false, 'fehler' => 'Die pushIT-Adresse muss mit https:// beginnen.'];
    }

    $daten = [
        'topic'    => (string) $push['topic'],
        'title'    => mb_strcut($titel, 0, WQ_PUSH_TITEL_MAX_BYTES, 'UTF-8'),
        'message'  => mb_strcut($text, 0, WQ_PUSH_TEXT_MAX_BYTES, 'UTF-8'),
        'priority' => max(1, min(5, $prioritaet)),
    ];
    if ($klick !== null && wq_push_url_ok($klick)) {
        $daten['click'] = $klick;
    }
    $aktionen = [];
    foreach (array_slice($knoepfe, 0, 3) as $knopf) {
        if (wq_push_url_ok((string) $knopf['url'])) {
            $aktionen[] = ['action' => 'view', 'label' => (string) $knopf['label'], 'url' => (string) $knopf['url'], 'clear' => true];
        }
    }
    if ($aktionen) {
        $daten['actions'] = $aktionen;
    }
    if ($folge !== null && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $folge)) {
        $daten['sequence_id'] = $folge;
    }

    try {
        $koerper = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $ch = curl_init($url . '/');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => WQ_PUSH_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $push['token'],
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS     => $koerper,
        ]);
        $antwort = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $fehlerNr = curl_errno($ch);
        curl_close($ch);
    } catch (Throwable $e) {
        return ['ok' => false, 'fehler' => 'Die Nachricht ließ sich nicht aufbauen.'];
    }

    // Nie den Token nennen, nur den Status. Die Bedeutung der Codes steht in
    // der Integrationsanleitung von pushIT.
    if ($antwort === false || $fehlerNr !== 0) {
        return ['ok' => false, 'fehler' => 'pushIT nicht erreichbar (curl-Fehler ' . $fehlerNr . ').'];
    }
    if ($status !== 200) {
        $deutung = [
            401 => 'Token ungültig oder erneuert.',
            403 => 'Topic gehört nicht zu diesem Token.',
            429 => 'Zu viele Nachrichten, später erneut.',
        ][$status] ?? '';
        return ['ok' => false, 'fehler' => trim('pushIT antwortet mit HTTP ' . $status . '. ' . $deutung)];
    }
    $gelesen = json_decode((string) $antwort, true);
    return ['ok' => true, 'id' => is_array($gelesen) ? (string) ($gelesen['id'] ?? '') : ''];
}

/**
 * Meldet eine neue Einreichung mit einem Knopf zur Freigabeseite.
 *
 * Im Text stehen Nummer, Titel und Umfang, bei einer Einladung zusätzlich
 * deren Kennung. Die E-Mail-Adresse der Lehrkraft steht nicht darin: Sie ist
 * im Admincenter zu sehen und hat auf dem Sperrbildschirm nichts zu suchen.
 *
 * @return array{ok: bool, fehler?: string, id?: string}
 */
function wq_push_einreichung(int $id, string $titel, int $anzahl, string $kennung = ''): array
{
    $push = wq_push_einstellungen();
    if ($push === null) {
        return ['ok' => false, 'fehler' => 'pushIT ist nicht eingerichtet.'];
    }
    $basis = function_exists('wq_basis_url') ? wq_basis_url() : '';
    $ziel = $basis . '/admin/freigabe.php?id=' . $id;

    $titel = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $titel)) ?: 'ohne Titel';
    $text = $titel . "\n" . $anzahl . ($anzahl === 1 ? ' Wort' : ' Wörter') . ', Einreichung Nummer ' . $id . '.';
    if ($kennung !== '') {
        $text .= "\n" . 'Über den Einmal-Link ' . $kennung . '.';
    }

    return wq_push_senden(
        $push,
        'wordQUEST: neue Wortliste',
        $text,
        4,
        $ziel,
        [['label' => 'Ansehen und freigeben', 'url' => $ziel]],
        'wq-einreichung-' . $id
    );
}

/** Probe aus dem Admincenter: Kommt auf dem Handy etwas an? */
function wq_push_probe(string $von): array
{
    $push = wq_push_einstellungen();
    if ($push === null) {
        return ['ok' => false, 'fehler' => 'pushIT ist nicht eingerichtet. Es fehlt die Datei pushit.php im Datenverzeichnis.'];
    }
    $basis = function_exists('wq_basis_url') ? wq_basis_url() : '';
    $ziel = $basis . '/admin/listen.php';
    return wq_push_senden(
        $push,
        'wordQUEST: Probe',
        'Diese Nachricht hat ' . $von . ' im Admincenter ausgelöst. Der Knopf öffnet die Wortlisten.',
        3,
        $ziel,
        [['label' => 'Wortlisten öffnen', 'url' => $ziel]]
    );
}
