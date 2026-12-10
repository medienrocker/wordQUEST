# wordQUEST, Admincenter

Diese Anleitung beschreibt die tägliche Arbeit im Admincenter: Einreichungen
freigeben, Wortlisten pflegen, Bilder zuordnen, Nutzung im Blick behalten.

Nicht hier, sondern in eigenen Dokumenten:

- **Installation, Deploy, Serverpfade, erster Superadmin:** `docs/DEPLOY.md`
- **Sicherheitsentscheidungen und offene Punkte:** `docs/SECURITY.md`
- **Bildmaterial selbst erzeugen:** `docs/BILD-PROMPTS.md`

---

## 1. Anmelden

Das Admincenter liegt unter **/admin/**.

![Die Anmeldung am Admincenter](bilder/admin-login.png)

Es gibt keine Selbstregistrierung. Zugänge richtet ein Superadmin ein.
Das Passwort liegt als Argon2id-Hash in der Datenbank. Nach mehreren
Fehlversuchen sperrt sich ein Konto eine Zeit lang selbst.

**Zwei Rollen:**

| Rolle | Darf |
|---|---|
| **admin** | alles Fachliche: Listen, Bilder, Einreichungen, Übersicht |
| **superadmin** | zusätzlich Konten anlegen, sperren und löschen |

Der letzte aktive Superadmin lässt sich nicht entfernen.
Konten verwaltest du unter **Admins**.

---

## 2. Übersicht

![Die Übersichtsseite](bilder/admin-dashboard.png)

Oben wählst du den Zeitraum: 7, 30, 90 Tage oder alles.

Alle Zahlen sind Summen ohne Personenbezug. Gespeichert werden weder
Adressen noch Kennungen noch Uhrzeiten, nur Tageszähler. Die Kinder können
die Zählung in der App außerdem abschalten.

**Genutzte Wortlisten** zeigt, was tatsächlich gebraucht wird.
Listen, die nie auftauchen, kannst du archivieren.

**Gespielte Runden und Trefferquote** zeigt je Spielmodus, wie gut es läuft.

**Schwierigste Vokabeln** ist die wichtigste Tabelle der Seite.
Ein Wort ganz oben hat meist eine mehrdeutige Übersetzung, ein unpassendes
Bild oder unglückliche Antwortmöglichkeiten. Das ist die Liste, mit der sich
die Wortlisten verbessern lassen.

![Ehrentafel und Klassen auf der Übersicht](bilder/admin-dashboard-klassen.png)

**Ehrentafel:** Du kannst einzelne Einträge entfernen und die Tafel ganz
abschalten. Gespeichert werden nur der gewürfelte Name, das Tier und die
Liste.

**Klassen:** Lehrkräfte legen Klassen selbst an, unter `/klasse.php`, ohne
Konto. Sichtbar ist hier nur, was zur Aufsicht nötig ist: Name, Code und
Umfang. Die Auswertung einer Klasse steht ausschließlich der Lehrkraft offen,
über ihren geheimen Link. Du kannst eine Klasse schließen oder löschen.

---

## 3. Wortlisten

![Die Seite Wortlisten](bilder/admin-wortlisten.png)

Die Seite hat fünf Abschnitte, von oben nach unten:

1. **Liste hochladen**
2. **Offene Einreichungen**
3. **Veröffentlichte Listen**
4. **Archiv**
5. **Abgelehnt**

### Liste hochladen

Möglich sind CSV, Excel (.xlsx), JSON oder eine einfach eingefügte Tabelle.
Erwartet werden zwei Spalten, englisch und deutsch. Eine Kopfzeile mit
Bezeichnungen wie `en`, `deutsch`, `emoji`, `kategorie` oder `beispiel` wird
erkannt und zugeordnet. Höchstens 512 KB und 500 Wörter.

**Nichts wird sofort sichtbar.** Auch was du selbst hochlädst, landet zuerst
als Einreichung und wird erst durch die Freigabe veröffentlicht.

### Einreichungen prüfen und freigeben

![Offene Einreichungen, veröffentlichte Listen und Archiv](bilder/admin-listen-freigabe.png)

Zu jeder offenen Einreichung gibt es drei Knöpfe:

- **ansehen** zeigt die vollständige Vorschau mit allen Wörtern, Bildern und
  Kategorien.

![Die Vorschau einer Einreichung](bilder/admin-einreichung.png)

- **freigeben** schreibt die Liste nach `wordlists/`. Sie ist danach sofort
  in der App.
- **ablehnen** verschiebt sie in den Abschnitt **Abgelehnt**.

Eine abgelehnte Einreichung ist nicht verloren. Ganz unten auf derselben
Seite steht sie unter **Abgelehnt** mit dem Knopf **zurückholen**. Danach
liegt sie wieder unter "Offene Einreichungen" und lässt sich freigeben.

### Veröffentlichte Listen

Je Liste gibt es **bearbeiten**, **Bilder** und **archivieren**.

**Archivieren** nimmt eine Liste aus der App, rührt die Datei aber nicht an.
Vermerkt wird nur der Name. Zurückholen geht jederzeit und ohne
Datenverlust. Erst **endgültig entfernen** löscht die Datei aus dem
Auslieferungsverzeichnis, und auch dann wird vorher eine Kopie abgelegt.

> **Wichtig für die Sicherung:** Über die Oberfläche freigegebene Listen
> liegen nur auf dem Server, nicht im Repository. Dasselbe gilt für
> hochgeladene Bilder. Beides gehört in die Datensicherung.
> Welche Verzeichnisse das genau sind, steht in `docs/DEPLOY.md`.

---

## 4. Einladungen: Einmal-Links für Lehrkräfte

Unter **Einladungen** stellst du einer Lehrkraft einen persönlichen Link
aus. Über ihn lässt sich **genau eine** Wortliste hochladen. Die Liste
landet wie jede andere unter **Wortlisten** und erscheint erst nach deiner
Freigabe in der App.

### Einen Link ausstellen

1. E-Mail-Adresse der Lehrkraft eintragen.
2. Wer mag, ergänzt eine Notiz, etwa Schule oder Anlass. Sie ist nur für dich.
3. Gültigkeit wählen: 3, 7, 14 oder 30 Tage. Voreingestellt sind 14.
4. **Link ausstellen.**

Danach zeigt die Seite den Link und einen Knopf, der dein Mailprogramm mit
fertigem Text öffnet. Öffnet sich nichts, steht der Text zum Kopieren
darunter.

**Der Link wird nur dieses eine Mal angezeigt.** Gespeichert ist allein ein
Prüfwert, aus dem er sich nicht zurückgewinnen lässt. Ist er weg, stellst du
mit **neu ausstellen** einen frischen aus. Ein noch offener alter Link wird
dabei von selbst widerrufen.

### Was die Tabelle zeigt

| Spalte | Bedeutung |
|---|---|
| **Kennung** | die ersten acht Zeichen des Links, zum Wiedererkennen |
| **Für** | die Adresse, für die er ausgestellt ist, und deine Notiz |
| **Stand** | offen, genutzt, abgelaufen, widerrufen oder gesperrt |
| **Geöffnet** | wie oft der Link aufgerufen wurde |

Eine Öffnung heißt nicht sicher, dass ein Mensch geklickt hat.
Mailprogramme und Virenscanner rufen Links oft selbst auf. Deshalb
verbraucht ein Aufruf auch nichts. Verbraucht ist der Link erst, wenn eine
Liste angenommen wurde.

**Gesperrt** wird ein Link nach zehn Versuchen, die die Prüfung nicht
bestanden haben. Das schützt den Server und ist kein Vorwurf an die
Lehrkraft. Unter **Verlauf** steht, woran jeder Versuch gescheitert ist.

### Wenn jemand meldet, der Link funktioniere nicht

Füge den Link unter **Link prüfen** ein. Du siehst, zu welcher Einladung er
gehört und in welchem Stand sie ist. Die häufigsten Fälle:

| Stand | Was tun |
|---|---|
| **kein Treffer** | Der Link ist unvollständig kopiert. Noch einmal schicken lassen oder neu ausstellen. |
| **genutzt** | Es ist schon eine Liste angekommen. Sie liegt unter Wortlisten. |
| **abgelaufen, gesperrt, widerrufen** | **neu ausstellen** und den neuen Link schicken. |

### Wer darf einreichen?

Unten auf der Seite steht ein Schalter. In der Grundeinstellung steht die
Seite "Wortliste einreichen" allen offen, Einmal-Links funktionieren
zusätzlich. Mit **Nur noch mit Einmal-Link annehmen** bekommen Besuchende
ohne Link einen Hinweis statt des Formulars. Das ist die Einstellung der
Wahl, sobald über die offene Seite Unerwünschtes ankommt.

### Benachrichtigung aufs Handy

Ist pushIT eingerichtet, kommt bei jeder neuen Einreichung eine Nachricht
mit dem Knopf **Ansehen und freigeben**. Er öffnet die Freigabeseite. Dort
meldest du dich an, siehst alle Wörter und tippst auf **Freigeben** oder
**Ablehnen**.

Freigegeben wird also nie aus der Nachricht heraus, sondern erst auf der
Seite, mit der Liste vor Augen. Mit **Probe aufs Handy schicken** prüfst du,
ob die Verbindung steht. Die Einrichtung steht in `docs/DEPLOY.md`.

### Was gespeichert wird

Adresse, Notiz, Zeitpunkte, Zähler und der Verlauf. Keine IP-Adresse.
Erledigte Einladungen werden nach 180 Tagen von selbst gelöscht, einzelne
kannst du vorher mit **löschen** entfernen. Eine darüber eingereichte Liste
bleibt in jedem Fall erhalten.

---

## 5. Eine Liste bearbeiten

![Der Listeneditor, oberer Teil](bilder/admin-bearbeiten.png)

Änderungen wirken **sofort in der App**. Vor jedem Speichern legt der Server
automatisch eine Sicherungskopie der bisherigen Fassung an. Ganz unten auf
der Seite steht **Frühere Fassungen**, dort holst du eine davon zurück.
Behalten werden die letzten zwölf.

### Titel und Beschreibung

Der Titel steht in der Wortlistenauswahl, die Beschreibung darunter.
Beides sehen die Kinder.

### Kategorien

Kategorien sortieren die Wörter in der App und lassen sich dort als Filter
anklicken. Die **Kennung** steht technisch in den Wörtern, zum Beispiel
`room`. Die **Beschriftung** sehen die Kinder, zum Beispiel "🏠 Räume".
Leere Zeilen am Ende sind Platz für neue Kategorien.

### Wörter

![Der Listeneditor, Wörtertabelle](bilder/admin-bearbeiten-woerter.png)

Die Tabelle zeigt 40 Wörter je Seite. Spalten sind Englisch, Deutsch, Emoji,
Kategorie, Beispielsatz und die deutsche Fassung des Satzes.

- Das Häkchen **weg** entfernt ein Wort beim Speichern.
  Verklickt? Nicht speichern, sondern die Seite neu laden. Oder nach dem
  Speichern die vorige Fassung unter "Frühere Fassungen" zurückholen.
- Die leeren Zeilen unten sind für neue Wörter.
- Ein Emoji reicht meistens und kostet keine Ladezeit. Ein Bild lohnt sich
  vor allem dort, wo kein passendes Emoji existiert.

**Sprachbrücke:** Es wird immer nur **eine** Zusatzsprache zugleich
bearbeitet, sonst hätte die Tabelle zwanzig Spalten. Wähle oben die Sprache
und klicke auf "anzeigen". Die übrigen Sprachen bleiben beim Speichern
unverändert. Die Zahl in Klammern sagt, wie viele Wörter diese Sprache schon
haben.

---

## 6. Bilder

![Die Bilderseite](bilder/admin-bilder.png)

Wähle oben eine Wortliste. Die Seite zeigt dann drei Abschnitte:

**Ohne Visualisierung** listet die Wörter, die weder Bild noch Emoji haben.
Die App zeigt dort einen farbigen Kreis mit dem Anfangsbuchstaben. Je Zeile
kannst du direkt eine Datei auswählen und hochladen.

**Mit Bild** zeigt die bereits zugeordneten Bilder. **Zuordnung lösen**
entfernt die Verknüpfung, die Datei bleibt liegen.

**Abgelegte Bilddateien** listet alles Hochgeladene. Löschen lässt sich nur,
worauf keine Liste mehr zeigt.

### Was beim Hochladen passiert

- Angenommen werden höchstens 6 MB und 40 Megapixel.
- Jedes Bild wird auf höchstens **256 Pixel Kantenlänge** verkleinert und als
  **WebP** gespeichert. Das ist die Größe, in der die App es anzeigt.
- Ist der Hintergrund fast, aber nicht ganz weiß, wird er auf reines Weiß
  gezogen. So passen Bilder aus verschiedenen Quellen optisch zusammen.
  Bilder mit dunklem Grund oder Verlauf bleiben unangetastet.

Gute Bildmotive entstehen nicht von selbst. `docs/BILD-PROMPTS.md` enthält
fertige Prompts, mit denen sich passende Bilder erzeugen lassen.

---

## 7. Foto in eine Wortliste verwandeln

![Die Fotoseite](bilder/admin-foto.png)

Für den Fall, dass eine Vokabelliste nur auf Papier existiert.

**Das Foto bleibt auf dem Gerät.** Es wird nicht hochgeladen, die
Texterkennung läuft vollständig im Browser. Abgeschickt wird nur die
Tabelle, die du in Schritt 3 bestätigst. Sie geht dann durch denselben
Einreichungsweg wie eine von Hand eingefügte Tabelle.

Drei Schritte:

1. **Foto auswählen.** Gerade von oben aufgenommen, gutes Licht, möglichst
   nur die Wortliste im Bild. Handschrift wird nicht erkannt, Lautschrift
   wird automatisch aussortiert. Bildschirmfotos gehen auch, dunkle werden
   automatisch erkannt und umgedreht.
2. **Texterkennung starten.** Beim ersten Mal lädt der Browser die
   Sprachdaten für Englisch und Deutsch, das dauert einen Moment. Danach
   liegen sie im Browserspeicher.
3. **Durchsehen und übernehmen.** Die Erkennung macht Fehler, das ist normal.
   Jede Zeile prüfen, falsche entfernen, den Rest korrigieren.

Diese Seite ist die einzige im Admincenter, die JavaScript braucht, und
bekommt deshalb eine eigene, eng gefasste Sicherheitsrichtlinie. Alle
anderen Seiten laufen ohne Skripte.

---

## 8. Wiederkehrende Aufgaben

| Wann | Was |
|---|---|
| **Bei jeder Einreichung** | ansehen, dann freigeben oder ablehnen. Abgelehntes bleibt zurückholbar. |
| **Wenn eine Lehrkraft eine Liste beisteuern möchte** | unter Einladungen einen Einmal-Link ausstellen und per Mail schicken. |
| **Monatlich** | "Schwierigste Vokabeln" durchgehen. Ein Wort ganz oben hat meist ein inhaltliches Problem, kein Lernproblem. |
| **Monatlich** | "Ohne Visualisierung" je Liste prüfen. Emoji reicht oft. |
| **Nach jedem Deploy** | Prüfliste in `docs/DEPLOY.md` abarbeiten. |
| **Regelmäßig** | Sicherung. Freigegebene Listen, hochgeladene Bilder und die Datenbank liegen nicht im Repository. |

Hinweis für Rückfragen aus dem Kollegium: Lernstände der Kinder liegen
ausschliesslich auf deren Geräten. Der Server kennt sie nicht, also gibt es
im Admincenter auch nichts zurückzusetzen oder auszulesen. Die Kinder
sichern ihren Stand bei Bedarf selbst, als Datei, QR-Code oder lesbare
Tabelle unter Üben.

---

## 9. Wenn etwas nicht stimmt

**Eine Liste ist versehentlich weg.**
Erst im **Archiv** nachsehen, dort steht "zurückholen". War es eine Änderung
im Editor, hilft **Frühere Fassungen** unten auf der Bearbeitungsseite.

**Eine Einreichung wurde versehentlich abgelehnt.**
Abschnitt **Abgelehnt** ganz unten auf der Seite Wortlisten, Knopf
**zurückholen**.

**Wörter wurden versehentlich mit "weg" markiert und gespeichert.**
**Frühere Fassungen**, die vorige Fassung zurückholen.

**Die App zeigt eine alte Fassung.**
Der Service Worker liefert die Oberfläche aus dem Cache. Wortlisten kommen
dagegen immer zuerst aus dem Netz. Wenn die Oberfläche alt aussieht, wurde
beim Deploy die Cache-Version nicht hochgezählt. Siehe `docs/DEPLOY.md`.

**Ein Einmal-Link funktioniert nicht.**
Unter **Einladungen** den Link bei **Link prüfen** einfügen. Der Stand und
der Verlauf sagen, woran es liegt.

**Die Anmeldung klappt nicht.**
Siehe `docs/DEPLOY.md`, Abschnitt "Anmeldung klappt nicht?".
