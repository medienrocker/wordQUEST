# wordQUEST, Sicherheit

Ergebnis des Audits vom September 2026 und Stand der Umsetzung.

Der zentrale Blickwinkel: Heute erstellt nur der Betreiber die Wortlisten, sie sind also vertrauenswürdig. **Sobald Lehrkräfte eigene Listen einreichen können, werden die JSON-Inhalte zu fremden Eingaben.** Die meisten Punkte hier betreffen genau diesen Übergang.

---

## Erledigt

### Bild-URLs aus Wortlisten gefiltert

Das Feld `img` nimmt eine beliebige URL. Das war kein XSS-Risiko, weil das Attribut doppelt gequotet und der Wert escaped ist, aber es war ein Zählpixel: Wer eine Liste einreicht, bekäme IP-Adresse, Gerät und Zeitpunkt jedes Kindes, das sie öffnet. Bei Minderjährigen ist das ein ernstes Datenschutzproblem.

Umgesetzt ist `safeImgUrl()` in `index.html`: nur HTTPS, nur der eigene Host und `img.bildungssprit.de`. Alles andere fällt auf Emoji oder den Buchstabenkreis zurück. Zusätzlich `referrerpolicy="no-referrer"`. Zweite Ebene ist die `img-src`-Direktive der CSP.

Geprüft: `data:`-URLs, `javascript:`-URLs, fremde Hosts und unverschlüsselte Verbindungen werden abgewiesen, ein Ausbruchsversuch aus dem Attribut wird zusätzlich URL-kodiert.

### Security-Header und CSP

`.htaccess` setzt jetzt Content-Security-Policy, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` und `Permissions-Policy`. `img-src` steht ohne Wildcard und ohne `data:`, `connect-src` auf `'self'`.

**Wichtig für Plesk:** Ist unter „Apache & nginx Settings" die Option *Serve static files directly by nginx* aktiv, liefert nginx `index.html` und die JSON-Dateien aus, ohne dass die `.htaccess` greift. Dann erscheinen die Header nur bei PHP-Antworten. Entweder die Option deaktivieren oder die Header zusätzlich unter „Additional nginx directives" mit `add_header … always;` setzen. Nach dem Deployment gegenprüfen:

```bash
curl -I https://wordquest.bildungssprit.de/
```

Unter Windows PowerShell 5.1 gibt es `-SkipHttpErrorCheck` nicht, dort:

```powershell
(Invoke-WebRequest https://wordquest.bildungssprit.de/ -UseBasicParsing).Headers
```

### Subresource Integrity auf den CDN-Ressourcen

canvas-confetti und animate.css werden von fremden CDNs geladen. Ohne Integritätsprüfung führt ein kompromittiertes CDN beliebigen Code in der App-Origin aus. Beide Einbindungen haben jetzt `integrity`, `crossorigin` und `referrerpolicy`. `celebrate()` prüft vor dem Aufruf, ob die Bibliothek überhaupt geladen wurde, damit ein fehlgeschlagener Integritätscheck das Spiel nicht bricht.

### Lernstand mitnehmen

**Kein Server beteiligt.** Die Übergabe läuft über eine Datei oder über den
Adressteil hinter der Raute. Der wird nie an einen Server geschickt, der
Lernstand bleibt also auf den beiden Geräten.

**Alles Eingelesene wird geprüft, bevor etwas überschrieben wird.** Formatmarke,
Wort-Kennungen gegen `^w[a-z0-9]{1,12}$`, jeder Wert auf eine Zahl, die Anzahl
gegen eine Obergrenze von 3000. Geprüft mit Nicht-Objekten, falscher
Formatmarke, `__proto__` als Kennung, `<script>` als Kennung, unlesbaren Werten
und 3100 Einträgen: alles abgewiesen, Boxwerte werden auf 1 bis 5 begrenzt.

**Überschrieben wird erst nach Rückfrage**, und die nennt Zahlen statt nur zu
warnen: wie viele Wörter kommen, von wann, wie viele bisher auf dem Gerät sind.

**Die QR-Bibliothek wird erst bei Bedarf geladen**, mit Integritätsprüfung,
`crossorigin` und `referrerpolicy`, wie die übrigen CDN-Einbindungen. Beim
Nachrüsten ist aufgefallen, dass `tesseract.js` auf den beiden Fotoseiten noch
ohne Integritätsprüfung eingebunden war. Das ist jetzt auch dort ergänzt.

### Service Worker und Update-Hinweis

Vorher cache-first ohne Revalidierung und mit unverändertem Cache-Namen. Wer `index.html` änderte, ohne `sw.js` anzufassen, lieferte an alle installierten Geräte dauerhaft die alte Datei aus. Ein behobener Fehler hätte die Schulgeräte nie erreicht.

Der erste Ansatz war, `index.html` auf network-first zu stellen. Das war falsch und ist zurückgenommen: Es hätte neues HTML mit altem, noch gecachtem CSS gemischt.

Gelöst ist es jetzt über den **Update-Hinweis**. Der neue Service Worker übernimmt nicht von selbst, sondern wartet. Die App prüft alle 15 Minuten und bei jedem Tab-Fokus aktiv auf eine neue Fassung und blendet dann unten eine Leiste ein. Erst die Zustimmung schaltet geschlossen um, alte und neue Dateien werden nie gemischt. Die Shell bleibt deshalb bewusst cache-first.

Damit erreichen Korrekturen installierte Geräte verlässlich, ohne dass jemand von Hand neu laden muss. Fremdursprünge fängt der Worker gar nicht mehr ab, und in den Cache kommen nur die Dateien der Shell.

**Regel für jedes Release: `CACHE_VERSION` in `sw.js` hochzählen.** Ohne diese Änderung bemerkt der Browser keine neue Fassung, und der Hinweis erscheint nie.

**Der Worker darf das Admincenter nicht anfassen.** Im Betrieb aufgetreten:
Ein Aufruf von `/admin/` zeigte die Lernapp statt der Anmeldung, weil der
Worker jede Navigation abfängt und die zwischengespeicherte `index.html`
ausliefert. Pfade unter `/admin` und `/api/` sind deshalb ausdrücklich
ausgenommen und gehen immer ans Netz.

Eine Einschränkung bleibt: Wer die Leiste mit „Später" wegklickt, bleibt vorerst auf der alten Fassung. Die Leiste erscheint beim nächsten Seitenaufruf erneut, es gibt also kein dauerhaftes Wegdrücken.

### Obergrenzen beim Laden von Wortlisten

Eine Liste mit 200.000 Einträgen legt ein altes Schul-Tablet lahm. Der Client begrenzt jetzt auf 500 Wörter je Liste und 120 Zeichen je Eintrag und meldet eine Kürzung sichtbar. `wordlists/index.php` überspringt Dateien über 512 KB.

Diese Grenzen sind Geräteschutz. **Beim späteren Upload müssen sie serverseitig nochmals erzwungen werden**, der Client ist dafür keine Instanz.

### Kleinere Härtungen

Der Wildcard `Access-Control-Allow-Origin: *` in `wordlists/index.php` ist entfernt, der Endpunkt wird nur gleichursprünglich genutzt. Kategorieschlüssel werden mit `Object.hasOwn` geprüft, damit `"cat": "constructor"` keine geerbten Eigenschaften nach oben holt. Der Fallback-Ladepfad kodiert Dateinamen jetzt wie der Hauptpfad. Punktestände aus dem Speicher werden gegen `NaN` abgesichert, und die Bestleistung kann nicht mehr unter den aktuellen Punktestand fallen.

---

## Ohne Befund geprüft

Damit klar ist, wo nicht nachgebessert werden muss:

- **Escaping.** `escapeHtml()` maskiert `&`, `<`, `>`, `"` und `'`. Jede erzeugte Attributstelle ist doppelt gequotet, ein zusätzliches `escapeAttr` ist nicht nötig. Alle `innerHTML`-Senken mit Wortlistendaten wurden einzeln durchgegangen und sind escaped. Antwortbuttons, Feedback und Fehlermeldungen laufen über `textContent`.
- **Keine dynamische Codeausführung.** Kein `eval`, kein `new Function`, kein `document.write`, keine dynamische Skripterzeugung.
- **Keine Verarbeitung von URL-Parametern.** Kein `location.search`, kein `location.hash`, kein `document.referrer`. Diese Angriffsklasse existiert in der App nicht.
- **localStorage.** Alle `JSON.parse`-Aufrufe auf Speicherwerte stehen in `try/catch`. Kein Speicherinhalt gelangt über `innerHTML` ins DOM.
- **`wordlists/index.php`.** Keine Auswertung von `$_GET`, `$_POST` oder `$_SERVER`, also kein Path Traversal. `glob()` ist auf das eigene Verzeichnis beschränkt, `basename()` verhindert Pfadanteile in der Ausgabe.
- **Kein Cache Poisoning über Fremdursprünge im Service Worker**, da nur Antworten vom Typ `basic` gespeichert werden.

---

## Serverseite, Stand nach WQ-7.1 und WQ-7.2

Die erste Serverschicht steht: PHP 8 mit SQLite, ein einziger Endpunkt
`api/stat.php` für die anonyme Statistik. Bewusst gewählt als Einstieg, weil
er ohne Login, ohne Upload und ohne ein einziges personenbeziehbares Datum
auskommt und trotzdem den gesamten Serverweg beweist.

**Wo die Daten liegen.** Die SQLite-Datei liegt unter `private/` als
Geschwister von `httpdocs` und ist über HTTP nicht erreichbar. Das ist die
wichtigste Einzelmaßnahme dieser Schicht. Der Pfad wird aus `__DIR__`
berechnet, nicht aus `DOCUMENT_ROOT`, und lässt sich über eine
`api/lib/config.local.php` überschreiben, die nie ins Repo kommt.

**Was gespeichert wird.** Ausschließlich Zähler: Tag, Bereich, Schlüssel,
Anzahl. Dazu je Vokabel die Summe richtiger und falscher Antworten über alle
Spielenden. Keine IP-Adresse, auch nicht gehasht. Keine Sitzungs- oder
Gerätekennung. Keine Uhrzeit feiner als der Kalendertag. Kein Spielername,
kein Punktestand. Damit entsteht kein Personenbezug.

**Warum es ohne Rate Limiting auskommt.** Ein offener Schreibendpunkt wäre
sonst ein Weg, die Platte vollzuschreiben. Hier ist stattdessen der
Schlüsselraum begrenzt: Listennamen müssen einer tatsächlich vorhandenen
Datei entsprechen, Modi und Bereiche kommen aus festen Positivlisten,
Wortlängen sind gedeckelt. Es lassen sich also keine erfundenen Zeilen
anlegen, nur vorhandene Zähler erhöhen. Die Zahlen sind damit als Hinweis zu
lesen, nicht als Beweis. Für den Zweck, schwierige Vokabeln zu finden,
genügt das.

Geprüft wurde gegen: erfundene Listennamen, Path Traversal im Listennamen,
falsche HTTP-Methode, kaputtes JSON, überlange Anfragen und zu viele
Ereignisse. Alle wurden abgewiesen oder still verworfen, ohne PHP-Fehler
nach außen.

**Weiterhin offen:** Sobald Uploads oder ein Login dazukommen, gelten die
Punkte im nächsten Abschnitt unverändert.

## Anmeldung und Rollen, Stand nach WQ-7.3

Zwei Rollen: `superadmin` verwaltet Konten, `admin` nur Inhalte.

**Passwörter** liegen ausschließlich als Argon2id-Hash in der Datenbank,
bcrypt als Rückfall, wenn die PHP-Installation Argon2id nicht mitbringt. Ein
veralteter Hash wird bei der nächsten Anmeldung still erneuert. Nie steht ein
Passwort im Repo oder in einer Konfigurationsdatei.

**Konten entstehen nur über die Kommandozeile** (`scripts/admin-anlegen.php`,
mit `PHP_SAPI`-Sperre gegen Webaufrufe). Das Passwort wird abgefragt statt als
Argument übergeben, sonst stünde es in der Prozessliste und in der
Shell-Historie. Folge dieser Entscheidung: Ein übernommenes Admin-Konto kann
sich keine weiteren Konten verschaffen.

**Gegen Benutzer-Enumeration und Timing-Angriffe** wird auch bei unbekanntem
Benutzernamen gegen einen festen Dummy-Hash geprüft, die Fehlermeldung ist
immer dieselbe, und eine zufällige Verzögerung von 150 bis 400 Millisekunden
überdeckt den Rest. Gemessener Unterschied zwischen unbekanntem Benutzer und
falschem Passwort: 59 Millisekunden, also deutlich innerhalb des Rauschens.

**Kontosperre** nach 10 Fehlversuchen für 15 Minuten. Läuft die Sperre ab, wird
der Fehlerzähler vollständig zurückgesetzt. Ohne das bliebe er auf 10 stehen,
und der nächste Fehlversuch löste sofort eine neue Sperre aus, das Konto wäre
praktisch dauerhaft zu. Genau das ist bei der Ersteinrichtung passiert und hat
eine Weile wie ein falsches Passwort ausgesehen. Der Zustand ist jetzt in
`admin-anlegen.php liste` sichtbar.

Während der Sperre wird
auch das richtige Passwort abgewiesen.

**Sitzung:** eigener Name `wqadmin`, Cookie mit `httponly`, `samesite=Strict`
und `secure` unter HTTPS, `use_strict_mode` und `use_only_cookies` gesetzt,
nach der Anmeldung `session_regenerate_id(true)` gegen Session-Fixation,
Leerlauf beendet die Sitzung nach 60 Minuten.

**CSRF:** 32 Byte aus `random_bytes`, Vergleich mit `hash_equals`, verlangt bei
jedem POST. Geprüft: Anmeldung ohne Token endet mit 403.

**Rollen werden serverseitig durchgesetzt.** `wq_verlange_rolle('superadmin')`
steht am Anfang jeder betroffenen Seite, das Ausblenden des Menüpunkts ist nur
Kosmetik. Geprüft: Ein normaler Admin bekommt auf `admins.php` 403, der
Menüpunkt fehlt ihm zusätzlich.

**Selbstaussperrung verhindert:** Die eigene Rolle lässt sich nicht ändern, das
eigene Konto nicht sperren, und der letzte aktive Superadmin kann weder
herabgestuft noch gesperrt werden.

**Das Admincenter kommt ohne JavaScript aus.** Seine Content-Security-Policy
setzt deshalb `script-src 'none'`, gesendet aus PHP heraus, weil
`.htaccess`-Header bei manchen Plesk-Konfigurationen nicht für PHP-Antworten
greifen. Teilvorlagen (`kopf.php`, `fuss.php`) antworten bei direktem Aufruf
mit 403.

### Zwei CSP-Header werden als Schnittmenge ausgewertet

Real passiert und hat lange gekostet: Die Anmeldung im Admincenter tat
nichts. Kein Fehler, keine Meldung, kein Protokolleintrag, in zwei Browsern
und auch im privaten Fenster. Mit `curl` funktionierte dieselbe Anmeldung
einwandfrei.

Ursache: Die `.htaccess` im Wurzelverzeichnis setzte `form-action 'none'`.
Das `kopf.php` des Admincenters setzte zwar `form-action 'self'`, aber **bei
mehreren CSP-Headern gilt immer die Schnittmenge**, und die strengere Angabe
gewinnt. Der Browser hat das Formular deshalb gar nicht erst abgeschickt.

Zwei Lehren daraus:

1. **`form-action 'none'` blockt still.** Es gibt keinen Serverfehler, keinen
   Eintrag im Zugriffsprotokoll und keine sichtbare Meldung. Nur die
   Browserkonsole verrät es. Wer serverseitig sucht, findet nichts.
2. **Eine Richtlinie kann eine andere nicht lockern, nur verschärfen.** Wer
   sie pro Verzeichnis überschreiben will, muss die Wurzelfassung passend
   halten. Hier steht deshalb auch dort `form-action 'self'`.

Beim nächsten unerklärlichen Verhalten im Browser zuerst die Konsole
öffnen, bevor serverseitig gesucht wird.

### Keine Serverinterna auf ausgelieferten Seiten

Real passiert: Die Anmeldeseite des Admincenters trug als Hilfestellung die
vollständigen Befehle zur Kontoverwaltung, inklusive Serverpfad
`/opt/plesk/php/8.4/bin/php`, Systembenutzer `bs_vps-user` und
Projektstruktur. Das ist eine Landkarte für jeden, der die Seite findet,
und es stand auf der einen Seite, die ohne Anmeldung erreichbar ist.

Entfernt. **Regel: Betriebswissen gehört in `docs/`, nie in eine Datei, die
der Server ausliefert.** Das gilt besonders für Anmeldeseiten und
Fehlermeldungen. Gegenprüfen lässt sich das mit:

```bash
grep -rn "opt/plesk\|bs_vps-user" admin/ api/ index.html
```

## Wortlisten-Upload, Stand nach WQ-7.4

**Die hochgeladenen Bytes werden nie veröffentlicht.** Das ist die zentrale
Entscheidung dieser Schicht. Geprüft wird die Struktur, geschrieben wird eine
frisch aus den geprüften Werten erzeugte Datei. Damit sind Polyglot-Dateien,
eingebetteter Code und unbekannte Felder ausgeschlossen, unabhängig davon, was
jemand hochlädt. Im Test verschwanden erfundene Felder wie `boeses_feld` und
`schadcode` restlos aus der veröffentlichten Datei.

**Einreichungen liegen in der Datenbank, nicht im Dateisystem.** Das erspart
Dateirechte, Pfadprüfungen und Aufräumarbeit, und der Upload berührt das
ausgelieferte Verzeichnis zu keinem Zeitpunkt.

**Geprüft wird der Inhalt, nicht die Dateiendung.** Eine `.json`-Endung sagt
nichts darüber aus, was in der Datei steht.

Weitere Grenzen: 512 KB je Datei, 500 Wörter, 120 Zeichen je Wort, 200 je
Beispielsatz, 40 Kategorien, JSON-Tiefe 8. Bild-Adressen müssen HTTPS sein und
von einem bekannten Host kommen, sonst werden sie mit Hinweis verworfen.
Dateinamen erzeugt der Server aus dem Titel; ein Titel wie `../../etc/passwd`
wird dabei zu `etc-passwd.json`.

Geprüft wurde gegen: PHP-Code im JSON-Mantel, HTML mit Skript, kaputtes JSON,
fehlende Pflichtfelder, fremde Bildhosts, unverschlüsselte Bild-Adressen,
Path Traversal im Titel, unbekannte Zusatzfelder, Upload ohne CSRF-Token und
Zugriff ohne Anmeldung. Alle wurden abgewiesen oder still bereinigt.

**Offener Punkt:** Über die Oberfläche freigegebene Listen liegen nur auf dem
Server, nicht im Repository. Sie gehören deshalb in die Sicherung, sonst gehen
sie bei einer Neueinrichtung verloren.

## Foto zu Liste, Stand nach WQ-9.5

**Die Texterkennung läuft im Browser, das Foto wird nie hochgeladen.** Das ist
hier nicht nur die sparsamere, sondern auch die richtige Lösung: Fotos aus
Lehrwerken sind urheberrechtlich heikel, und was das Geraet nie verlässt, kann
auch nicht auf dem Server liegen bleiben. Abgeschickt wird ausschließlich die
vom Menschen bestätigte Tabelle als Text.

**Es gibt keinen zweiten Weg in den Server.** Der bestätigte Text läuft durch
genau dieselbe Import- und Prüfkette wie eine von Hand eingefügte Tabelle und
landet als Einreichung, nicht als veröffentlichte Liste.

**Die Fotoseite ist die einzige Seite des Admincenters mit JavaScript.** Sie
bringt deshalb eine eigene, enger begründete Richtlinie mit: Skript nur von
sich selbst und dem CDN, WebAssembly erlaubt, Worker nur aus Blob. Alle anderen
Seiten bleiben bei `script-src 'none'`. Damit die beiden sich nicht
gegenseitig aufheben, entfernt `admin/.htaccess` für diese eine Datei den
geerbten Header, denn mehrere CSP-Header gelten immer als Schnittmenge.

**Keine KI auf dem Server.** Ein Vision-Modell, das Fotos zuverlässig liest,
braucht mehrere Gigabyte und eine Grafikkarte. Auf einer geteilten Plesk-Box
mit weiteren Auftritten ist das keine Option. Gebraucht wird ohnehin nur OCR,
und die ist klein genug für den Browser.

## Bilderverwaltung, Stand nach WQ-7.5

**Die hochgeladenen Bytes werden nie ausgeliefert.** GD erzeugt aus dem Bild
ein neues WebP, und nur dieses wird gespeichert. Das ist der entscheidende
Punkt, denn er macht die ganze Klasse der Polyglot-Angriffe gegenstandslos:
Was hinter oder zwischen den Bilddaten steckt, überlebt das Neucodieren nicht.
Getestet mit einem gültigen PNG, an das Fremddaten angehängt wurden, sie waren
im Ergebnis restlos verschwunden.

**Der Typ kommt aus dem Inhalt, nicht aus der Endung.** `finfo` liest die
Datei, erlaubt sind JPEG, PNG, WebP und GIF. Eine Textdatei mit der Endung
`.jpg` wird abgewiesen.

**Einfarbig helle Hintergründe werden auf Weiss gesetzt.** Bildmodelle
liefern selten reines Weiss, und in der App sitzen die Bilder auf weissen
Karten, wo sich ein Farbstich als schwaches Quadrat abzeichnet. Umgesetzt wird
nur, wenn alle vier Ecken dieselbe helle Farbe tragen. Ein randlos gefülltes
Motiv, ein Verlauf oder ein dunkler Grund bleiben unangetastet, sonst würde
ein Bild zerschnitten, das die Fläche bis zum Rand nutzt.

**SVG ist ausgeschlossen, auch nach Typprüfung.** SVG ist ein Dokumentformat
mit Skriptfähigkeit und würde beim direkten Aufruf im Ursprung der App laufen.
Damit ist Punkt 6 der Liste weiter unten erledigt.

**Der Dateiname kommt vom Server.** Gebildet wird er aus dem englischen Wort,
reduziert auf Kleinbuchstaben, Ziffern und Bindestriche, auf 40 Zeichen
gekürzt, bei Namensgleichheit durchnummeriert. Ein Wunschname wie
`../../.htaccess` wird dadurch zu `htaccess.webp` und landet zwingend in
`img/auto/`. Auch der Listenname und der Name beim Löschen laufen durch
`basename()`.

**Zwei Obergrenzen gegen Dekompressionsbomben:** 6 MB Eingangsgröße und
40 Megapixel. Die zweite ist die wichtigere, denn ein kleines PNG kann sich
beim Entpacken auf Gigabyte ausdehnen. Geprüft wird vor dem Laden, mit
`getimagesize`.

**Gelöscht wird nur, worauf keine Liste mehr zeigt.** Vor dem Löschen sucht
der Server die Adresse der Datei in allen Wortlisten. Das verhindert die
stille Bildleiche in einer veröffentlichten Liste.

**Die App nimmt weiterhin nur Bilder aus dem eigenen Ursprung oder von
`img.bildungssprit.de`.** `safeImgUrl()` weist `javascript:`, `data:` und
fremde Hosts ab. Für den eigenen Ursprung ist die Prüfung auf `https`
entfallen, weil eine gleichherkünftige Datei ohnehin so vertrauenswürdig ist
wie die Seite selbst und sie sonst beim lokalen Entwickeln unsichtbar wäre.

**`img/auto/` liegt nicht im Repository.** Die Dateien entstehen nur auf dem
Server und gehören deshalb in die Sicherung, siehe `DEPLOY.md`.

## Öffentliche Einreichungen, Stand nach WQ-8.1 und WQ-8.2

Mit `einreichen.php` gibt es zum ersten Mal einen Weg in den Server, der ohne
Anmeldung offensteht. Entsprechend eng ist er gefasst.

**Es entsteht keine Datei auf dem Server.** Eine hochgeladene Tabelle wird
gelesen, geprüft und als Einreichung in die Datenbank geschrieben. Die
hochgeladene Datei überlebt die Anfrage nicht. Damit gibt es nichts, was
jemand später direkt aufrufen könnte, und die Punkte 1 bis 3 der Liste weiter
unten sind gegenstandslos geworden.

**Es gibt keinen zweiten Weg hinein.** Eine öffentliche Einreichung läuft
durch genau dieselbe Import- und Schemaprüfung wie ein Upload im Admincenter
und landet mit Status "neu". Veröffentlicht wird ausschliesslich von Hand, und
auch dann nicht der eingereichte Text, sondern eine neu erzeugte Datei aus den
geprüften Werten.

**Spamschutz in drei Stufen, ohne CAPTCHA:**

1. **Honigtopf.** Ein Feld, das für Menschen unerreichbar ist: aus dem Fluss
   genommen, nicht per Tabulator erreichbar, `aria-hidden`. Ist es ausgefüllt,
   wird abgelehnt, ohne zu verraten, was aufgefallen ist.
2. **Mindestzeit.** Der Zeitpunkt des Seitenaufrufs steht signiert im Formular
   und wird mit HMAC geprüft. Ohne Signatur ist die Mindestzeit wertlos, weil
   sich der Zeitstempel sonst einfach zurückdatieren liesse. Unter vier
   Sekunden gilt als Maschine, nach zwei Stunden ist das Formular abgelaufen.
3. **Taktbremse.** Fünf Einreichungen je Stunde und zwanzig je Tag pro
   Anschluss.

**Die Adresse der Absenderin wird nie gespeichert.** Für die Taktbremse
gespeichert wird ein HMAC, dessen Schlüssel den Tag enthält. Damit ist eine
Kennung am Folgetag keiner Adresse mehr zuzuordnen, auch nicht mit dem
Serverschlüssel. Zusätzlich werden Einträge älter als 24 Stunden bei jeder
Prüfung gelöscht.

**Der Serverschlüssel liegt neben der Datenbank**, also ausserhalb des
Docroots, wird beim ersten Bedarf aus `random_bytes(32)` erzeugt und mit
Rechten 0600 abgelegt.

**Bewusst ohne CSRF-Token.** Ein Token bräuchte eine Sitzung und damit ein
Cookie für jede Besucherin, was der cookiefreien Auslegung der öffentlichen
Seiten widerspricht. Sinnvoll wäre es auch nicht: Es gibt hier keine Anmeldung
und keinen Zustand, den ein fremder Absender missbrauchen könnte. Was wirklich
droht, ist Spam, und dagegen wirken die drei Stufen oben. Die signierte
Zeitmarke ist zusätzlich ein schwaches Formularmerkmal, denn ohne einen Aufruf
der Seite lässt sie sich nicht erzeugen.

**Alles, was von aussen kommt, wird im Admincenter escaped ausgegeben.** Name,
Kontakt, Bemerkung und Titel sind Freitext von Fremden. Geprüft mit
`<script>`, `<img onerror>` und einem Anführungszeichen-Ausbruch im
Attributkontext: alles landet als Text auf der Seite, nichts als Markup.
Zusätzlich werden Steuerzeichen beim Annehmen entfernt und die Länge begrenzt.

**Die Benachrichtigung geht über angemeldetes SMTP, nie über `mail()`.**
Verschlüsselt wird immer, entweder von Anfang an oder über STARTTLS, und das
Zertifikat wird geprüft. Betreff und Adressen laufen durch einen Filter, der
Zeilenumbrüche und Nullbytes entfernt: Ohne den liesse sich über einen
Zeilenumbruch im Betreff eine eigene Empfängerzeile einschmuggeln. Der
Nachrichtentext geht als Base64 hinaus, womit die Zeilenlängengrenze und die
Punktregel am Zeilenanfang zugleich erledigt sind. Scheitert die Anmeldung,
steht das Passwort in keiner Meldung und in keinem Protokoll.

**Die Mail enthält keine personenbezogenen Angaben.** Nummer, Titel und Umfang
genügen. Name, Kontakt und Bemerkung bleiben im Admincenter, denn eine Mail
läuft über fremde Server.

**Ein stummer Mailserver bricht nichts.** Die Einreichung ist gespeichert,
bevor der Versand überhaupt beginnt. Scheitert er, steht das im Protokoll
ausserhalb des Docroots, die Absenderin bekommt trotzdem ihre Bestätigung, und
der Zähler im Admincenter zeigt die offene Einreichung.

**Die Seite braucht eine eigene Richtlinie**, weil die Texterkennung Skript,
WebAssembly, einen Worker aus einem Blob und die Sprachdaten benötigt. Sie
setzt sie aus PHP, und die `.htaccess` entfernt für genau diese Datei den
geerbten Header, denn mehrere CSP-Header gelten immer als Schnittmenge.

## Einmal-Links und Freigabe vom Handy

Mit den Einladungen stellt der Betreiber einer Lehrkraft einen persönlichen
Link aus, über den sich genau eine Liste hochladen lässt. Der Link ist ein
Schlüssel, und entsprechend ist er gebaut.

**Der Schlüssel ist nicht zu erraten und liegt nicht in der Datenbank.** Er
besteht aus 32 Zufallsbytes aus `random_bytes`. Gespeichert wird nur sein
SHA-256, dazu die ersten acht Zeichen als sichtbare Kennung. Wer die
Datenbank oder eine Sicherung liest, hält damit keinen nutzbaren Link. Folge
davon: Der Link wird im Admincenter genau einmal angezeigt. Zum
Nachvollziehen dient **Link prüfen**: Ein eingefügter Link wird gehasht und
der Einladung zugeordnet.

**Ein Aufruf verbraucht nichts.** Mailprogramme, Virenscanner und
Messenger-Vorschauen rufen Links ab, bevor ein Mensch sie sieht. Würde schon
der Aufruf zählen, wäre der Link oft verbraucht, bevor er ankommt. Verbraucht
wird erst mit einer Liste, die die Prüfung bestanden hat. Ein abgewiesener
Versuch lässt den Link gültig.

**Verbrauch und Speichern sind eine Transaktion.** Die Bedingung "noch offen
und nicht abgelaufen" steht im `UPDATE` selbst, die Einreichung wird in
derselben Transaktion geschrieben. Von zwei gleichzeitigen Absendungen
gewinnt genau eine, und scheitert das Speichern, ist die Einladung nicht
verbraucht. Die zweite Absendung sieht statt einer Fehlermeldung den
Hinweis, dass die Liste angekommen ist. Das fängt auch den Doppelklick ab.

**Drei Wege, einen Link zu beenden:** Er läuft ab (3 bis 30 Tage,
voreingestellt 14), er lässt sich widerrufen, und er sperrt sich nach zehn
abgewiesenen Versuchen selbst. Die Sperre ersetzt bei Einladungen die
Taktbremse je Anschluss. Die wäre hier falsch, weil sich ein ganzes
Kollegium oft eine Adresse teilt, und unnötig, weil die Berechtigung im Link
steckt. Ohne Grenze könnte aber, wer einen Link hält, die teure
Importprüfung beliebig oft anstoßen. Honigtopf und Mindestzeit gelten
weiter.

**Der Link ist an eine Adresse gebunden, nicht an eine Person.** Wer ihn
weitergibt, gibt das Hochladen weiter. Das ist hingenommen: Der Schaden ist
eine Liste in der Warteschlange, und sie ist der Einladung zugeordnet. Eine
Abfrage der Adresse vor dem Hochladen wäre nur eine Hürde, denn wer die Mail
hat, kennt auch die Adresse.

**Der Schlüssel steht in der Adresse, und das ist eingegrenzt.** Ein
Abfrageteil landet im Zugriffsprotokoll des Servers und im Browserverlauf.
Deshalb: Der Link gilt einmal, die Seite setzt `Referrer-Policy:
no-referrer`, `Cache-Control: no-store` und `X-Robots-Tag: noindex`, und das
Formular schickt an die Adresse ohne Abfrageteil, sodass der Schlüssel nach
dem Absenden nicht mehr in der Adresszeile steht. Ein verbrauchter Schlüssel
im Protokoll ist wertlos.

**Die Adresse im Link kommt aus der Konfiguration, nie aus der Anfrage.**
`basis_url` in `config.php` ist fest. Aus dem Host-Kopf abgeleitet, ließe
sich dem Admincenter ein Link auf einen fremden Server unterschieben.

**Der Kontakt kommt aus der Einladung, nicht aus dem Formular.** Ein
mitgeschicktes Feld `kontakt` wird bei einem Einmal-Link verworfen. Sonst
ließe sich die Zuordnung zur eingeladenen Adresse überschreiben.

**Verschickt wird aus dem eigenen Mailprogramm.** Das Admincenter erzeugt
einen `mailto:`-Link mit fertigem Text. Der Server verschickt keine Mails an
fremde Adressen, er wird damit weder zum Spamversender noch braucht er dafür
ein Postfach mit Versandrecht.

**Was gespeichert wird, und wie lange.** Adresse, Notiz, Zeitpunkte, Zähler
für Öffnungen und abgewiesene Versuche, dazu ein Verlauf mit dem Grund jeder
Abweisung. Keine IP-Adresse, wie überall in diesem Projekt. Die Adresse
einer Lehrkraft ist ein personenbezogenes Datum, deshalb werden erledigte
Einladungen nach 180 Tagen samt Verlauf gelöscht und lassen sich vorher
einzeln entfernen. Die Seite sagt der Lehrkraft, was gespeichert ist.

**Bei Missbrauch** führt jede Einreichung über die Kennung zur Einladung und
damit zur Adresse. Mit dem Schalter "Nur noch mit Einmal-Link annehmen"
schließt sich zusätzlich die offene Seite.

### Der Knopf in der Benachrichtigung gibt nichts frei

Bei einer neuen Einreichung geht über pushIT eine Nachricht aufs Handy, mit
dem Knopf "Ansehen und freigeben". Drei Bauweisen waren möglich:

| Bauweise | Entscheidung |
|---|---|
| Der Knopf gibt direkt frei (ntfy-Aktion `http`) | **Verworfen.** Veröffentlicht würde ohne Anmeldung und ohne einen Blick auf den Inhalt, für Kinder sichtbar. pushIT schließt diese Aktion außerdem selbst aus. |
| Der Knopf öffnet einen signierten Link, der ohne Anmeldung freigibt | **Verworfen.** Dann läge ein Freigabeschlüssel in jeder Nachricht, und die Regel von pushIT lautet: keine Geheimnisse im Link. |
| Der Knopf öffnet die Freigabeseite hinter der Anmeldung (Aktion `view`) | **Gewählt.** Im Link steht nur die Nummer der Einreichung. |

Freigegeben wird damit immer angemeldet, per POST mit CSRF-Token und mit der
ganzen Liste vor Augen. Wer die Nachricht abfängt, landet vor der Anmeldung.

**Die Anmeldung merkt sich das Ziel, aber nur dieses eine.** Nach der
Anmeldung geht es zur Freigabeseite weiter. Angenommen wird als Ziel
ausschließlich `freigabe.php?id=<Zahl>`. Ein frei wählbares Ziel wäre eine
offene Weiterleitung über die echte Anmeldeseite. Geprüft mit fremden
Adressen, `//`-Adressen, angehängten Parametern und Zeilenumbrüchen.

**In der Nachricht steht keine Adresse der Lehrkraft.** Titel, Umfang, Nummer
und die Kennung des Links genügen. Eine Nachricht erscheint auf dem
Sperrbildschirm.

**Zugangsdaten für pushIT liegen außerhalb des Docroots** in
`private/pushit.php`. Der Token steht nur im Kopf `Authorization`, gesendet
wird nur an `https://`, und eine Fehlermeldung nennt nur den Status, nie den
Token. Ein stummer Push-Dienst bricht nichts: Die Einreichung ist vorher
gespeichert, der Versand hat ein Zeitlimit von sechs Sekunden, und der
Zähler im Admincenter zeigt die offene Einreichung unabhängig davon.

### Geprüft

Mit `php scripts/test-einladungen.php` (65 Fälle gegen eine Datenbank im
Arbeitsspeicher) und einmal von Hand gegen den lokalen Server mit echtem
Browser: ausstellen, als Lehrkraft hochladen, Nachricht an einen lokalen
Empfänger, Anmeldung mit Rücksprung, Freigabe auf Handybreite. Dabei
gefunden und behoben:

- Das Aufräumen hätte alle erledigten Einladungen sofort gelöscht statt nach
  180 Tagen. Ursache: PDO bindet Werte über `execute()` als Text, und SQLite
  vergleicht einen Ausdruck wie `COALESCE(…)` dann nicht nach Wert, jede Zahl
  gilt als kleiner als jeder Text. Die Grenze wird jetzt ausdrücklich als
  Zahl gebunden.
- Bei gültigem Link erschien zusätzlich die Karte "Dieser Link ist nicht
  gültig". Aufgefallen erst im Browser, kein Logiktest hätte es gezeigt.

**Nicht lokal belegbar** und deshalb nach dem Deploy auf dem Server zu
prüfen: der echte Versand über pushIT mit Knopf auf dem Handy, und zwei
wirklich gleichzeitige Absendungen. Der lokale PHP-Server arbeitet Anfragen
nacheinander ab.

## Listeneditor im Admincenter

Der Editor schreibt zum ersten Mal direkt in eine veröffentlichte Liste, also
in eine Datei, die Kinder im Unterricht laden. Drei Vorkehrungen dazu:

**Auch hier wird nicht geschrieben, was hereinkam**, sondern was
`wq_wortliste_pruefen()` zurückgibt. Der Editor hängt damit an derselben
Schranke wie jeder Upload: Längen, Anzahl, erlaubte Felder, Bildadressen.

**Vor jedem Überschreiben entsteht eine frühere Fassung** unter
`private/versionen/`, also ausserhalb des Docroots. Aufbewahrt werden die
letzten zwölf. Damit ist ein versehentlich entferntes Wort oder eine gelöschte
Kategorie kein Verlust mehr, sondern ein Klick im Editor. Auch das Zurückholen
legt vorher eine Fassung an, ist also selbst umkehrbar.

**Archivieren fasst die Datei nicht an.** Vermerkt wird nur der Dateiname in
`private/archiv/archiv.json`, und `wordlists/index.php` überspringt diese
Listen. Das ist mit Absicht so gebaut: Das Auslieferungsverzeichnis ist
zugleich ein Git-Arbeitsverzeichnis, und je weniger der Server dort bewegt,
desto ruhiger läuft der nächste Deploy.

**Entfernen löscht nichts.** Eine archivierte Liste lässt sich aus
`wordlists/` entfernen, wandert dabei aber als Kopie nach
`private/archiv/dateien/`. Aufgeräumt wird dort nur von Hand. Eine Wortliste
ist Arbeit von Menschen, die soll ein Fehlklick nicht vernichten können.
Zusätzlich fragt die Seite vorher nach, in einem eigenen Schritt, weil es im
Admincenter kein JavaScript und damit keinen Bestätigungsdialog gibt.

**Geschrieben wird über eine Nebendatei und `rename`**, damit die App nie eine
halb geschriebene Liste sieht. Scheitert das Umbenennen, wird kurz erneut
versucht und zuletzt geradeheraus geschrieben. Unter Linux tritt der Fall
nicht auf, unter Windows schon, wenn ein Virenscanner oder ein Ordnerabgleich
die Datei offen hält. Ein Speichern, das stillschweigend nichts tut, ist die
unangenehmere Variante.

**Abgeschnittene Formulare werden erkannt.** PHP nimmt je Anfrage nur
`max_input_vars` Felder entgegen, standardmässig 1000, und verwirft den Rest
**ohne jede Meldung**. Bei 500 Wörtern mal sieben Feldern wäre das erreicht,
und ein Speichern hätte stillschweigend Wörter gelöscht. Deshalb wird in
Seiten zu 40 Wörtern gearbeitet, und zusätzlich vergleicht der Server die Zahl
empfangener Zeilen mit der erwarteten. Stimmen sie nicht überein, wird gar
nichts gespeichert. Geprüft mit einer absichtlich verkürzten Anfrage: Die
Liste blieb unverändert.

**Kategorie-Kennungen werden auf Buchstaben, Ziffern, Strich und Unterstrich
beschränkt.** Sie landen in den Wörtern und in der Filterleiste der App.

**Bild-Adressen: eigene Pfade und fremde Hosts getrennt geprüft.** Erlaubt ist
entweder ein Pfad unterhalb von `img/` oder eine HTTPS-Adresse von einem
bekannten Host. Der erste Fall hat lange gefehlt, und das war ein stiller
Datenverlust: Der Editor schickt jede Liste beim Speichern durch die Prüfung,
und dabei flogen sämtliche über die Bilderseite zugeordneten Bilder wieder
heraus. Aufgefallen ist es erst, als die ersten mitgelieferten Bilder
dazukamen. Der eigene Pfad ist eng gefasst: kein führender Schrägstrich, kein
Schema, kein `..`, kein Rückwärtsschrägstrich, keine Abfrage und nur
Bildendungen. Geprüft mit 19 Fällen, darunter `img/../../etc/passwd`,
`img/wq/schad.php` und `img/wq/schad.svg`.

## Ehrentafel, Stand nach WQ-8.3

Die Tafel ist der erste Ort, an dem etwas von einem Gerät auf eine Seite
gelangt, die andere Kinder lesen. Entsprechend eng ist sie gefasst.

**Es gibt kein Freitextfeld.** Der Server prüft den gemeldeten Namen gegen
dieselben Wortlisten, aus denen die App ihn würfelt, und verlangt, dass das
Emoji zum Tier passt. Nur eine Kombination, die die App wirklich erzeugen
kann, wird angenommen. Geprüft mit allen 1320 möglichen Namen, die alle
durchgehen, und mit `<script>alert(1)</script>`, falscher Adjektivendung und
unpassendem Emoji, die alle abgewiesen werden.

**Gespeichert wird nur, was auf der Tafel steht:** Name, Tier, welche Listen
und der Zeitpunkt vom Server. Keine Punktzahl, keine Dauer, keine
Gerätekennung, keine Adresse. Die App zeigt "vor zwei Stunden" statt einer
Uhrzeit, denn eine Uhrzeit verriete, wann ein bestimmtes Kind gelernt hat.

**Zwei Bremsen gegen das Vollschreiben:** Dieselbe Meldung binnen sechs
Stunden zählt einmal, und je Anschluss sind zwanzig Einträge am Tag möglich.
Genutzt wird dieselbe Kennung wie bei den Einreichungen, ein HMAC mit
tageweise wechselndem Schlüssel, aus dem sich keine Adresse zurückrechnen
lässt. Die Tafel behält die letzten 200 Einträge.

**Abschaltbar ohne Dateizugriff.** Ein Schalter in der Übersicht des
Admincenters legt die Tafel still, die App blendet den Bereich dann aus. Die
Einträge bleiben erhalten, und einzelne lassen sich dort entfernen.

**Mitmachen ist freiwillig.** In der App lässt sich die Teilnahme abschalten,
ohne die Tafel selbst auszublenden.

## Klassenmodus

Der Modus ist so gebaut, dass eine Lehrkraft einzelne Kinder gar nicht sehen
**kann**, nicht so, dass sie es nur nicht soll.

**Gespeichert werden ausschliesslich Summen je Klasse**, in derselben Form wie
die anonyme Gesamtstatistik: Tageszähler und Trefferquoten je Vokabel. Es gibt
keine Tabelle mit einer Zeile je Gerät, also auch keine, die sich auswerten
liesse.

**Keine Gerätekennung.** Gezählt werden Beitritte, also wie oft der Code
eingegeben wurde. Eine Zahl verschiedener Geräte liesse sich nur mit einer
Kennung ermitteln. Die Anzeige heisst deshalb "Beitritte" und nicht "Kinder".

**Mindestzahl vor der ersten Zahl.** Unter drei Beitritten zeigt die Übersicht
gar nichts. Eine Klassensumme aus einem einzigen Gerät ist keine Summe,
sondern der Lernstand eines Kindes.

**Der Lehrkraft-Link ist der einzige Schlüssel.** 16 zufällige Bytes, kein
Konto, kein Passwort. Die Seite setzt `X-Robots-Tag: noindex, nofollow`, und
die `.htaccess` tut es noch einmal, damit der Link in keinen Suchindex gerät.

**Codes verraten nichts.** Ein unbekannter und ein abgelaufener Code
bekommen dieselbe Antwort. Sonst liesse sich durch Ausprobieren herausfinden,
welche Codes vergeben sind. Die Zeichen sind ohne Verwechslungsgefahr gewählt,
kein I und l, kein O und 0, weil der Code an der Tafel steht und abgetippt
wird.

**Getrennte Tabellen statt eines gemeinsamen Schlüssels.** Löscht eine
Lehrkraft ihre Klasse, verschwinden deren Zahlen restlos, ohne die
Gesamtstatistik anzurühren. Geprüft: nach dem Löschen null Klassenzeilen, die
728 Fragen der Gesamtstatistik unverändert.

**Die Mindestzeit gilt nur beim Anlegen.** Wer den geheimen Link besitzt, hat
sich ausgewiesen; eine Wartezeit vor dem Bestätigen wäre dort nur eine Falle,
weil die Rückfrage eine frische Marke erzeugt. Genau das ist im Test
aufgefallen.

## Vor dem Postfach zwingend zu erledigen

Diese Punkte sind noch offen und dürfen nicht übersprungen werden, sobald Lehrkräfte hochladen können.

1. ~~**Uploads außerhalb der Document Root.**~~ **Gegenstandslos mit WQ-8.2:** Es entsteht gar keine Datei, Eingereichtes geht sofort in die Datenbank. Ursprünglicher Punkt: Das Verzeichnis `httpdocs/wordlists/` ist per HTTP erreichbar und PHP ist aktiv. Eine hochgeladene `.php` wäre Codeausführung, eine `.html` oder `.svg` wäre gespeichertes XSS in der App-Origin, eine `.htaccess` würde jede Schutzmaßnahme aufheben. Einreichungen gehören nach `…/private/`, ausgeliefert wird über einen PHP-Reader mit festem `Content-Type`.
2. ~~**Dateinamen serverseitig erzeugen**~~ **Erledigt:** Veröffentlichte Dateinamen erzeugt `wq_dateiname_aus_titel()`, Bilddateinamen `wq_bild_dateiname()`. Ursprünglicher Punkt:, etwa `bin2hex(random_bytes(8)) . '.json'`. Der Originalname nur als Metadatum.
3. ~~**Freigabe-Workflow vom Auslieferungsverzeichnis trennen.**~~ **Erledigt mit WQ-7.4:** Einreichungen liegen in der Datenbank, `wordlists/` sieht sie nie. Ursprünglicher Punkt: `index.php` listet mit `glob('*.json')` alles, was im Ordner liegt. Schreibt das Postfach dorthin, ist jede Einreichung sofort live. Einreichungen gehören in eine Quarantäne, die `index.php` nicht scannt.
4. ~~**Schema- und Größenprüfung serverseitig**~~ **Erledigt mit WQ-7.4:** `wq_wortliste_pruefen()` mit `JSON_THROW_ON_ERROR` und begrenzter Tiefe. Ursprünglicher Punkt:, mit `json_decode` und `JSON_THROW_ON_ERROR`, danach Strukturprüfung gegen das Wortlistenschema.
5. ~~**Rate Limiting am öffentlichen Endpunkt.**~~ **Erledigt mit WQ-8.2**, siehe oben. Ursprünglicher Punkt: Honeypot-Feld, Mindestzeit zwischen Formularaufruf und Absenden, Zähler pro Adresse. Die zur Begrenzung genutzte Adresse nicht dauerhaft speichern.
6. ~~**SVG gehört nicht auf die Positivliste erlaubter Bildformate.**~~ **Erledigt mit WQ-7.5:** SVG wird abgewiesen, und jedes angenommene Bild wird verpflichtend nach WebP neu codiert.
7. **`'unsafe-inline'` aus der CSP entfernen.** Dafür muss das Anwendungsskript aus `index.html` in eine eigene Datei wandern und die `onclick`-Attribute müssen durch `addEventListener` ersetzt werden. Das Muster dafür ist im Code bereits vorhanden.

---

## Beim Deployment prüfen

Diese Dateien gehören **nicht** auf den Server: `_RAW/`, `index2.html`, `docs/`, `scripts/`, `.git/`. Die `.htaccess` sperrt sie zusätzlich, aber der sicherste Weg ist, sie gar nicht erst hochzuladen. Beim Umstieg auf Deployment per `git pull` entfällt das Problem weitgehend, weil `.gitignore` bereits greift.
