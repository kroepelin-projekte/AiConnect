# Was AiConnect indiziert

Diese Übersicht beantwortet zwei Fragen: **Welche Objekttypen liest der Harvester ein?** und
**Was genau von einem Objekt landet im Index?** Sie richtet sich an Administration und
Datenschutz.

## Die drei Regeln, die für alles gelten

1. **Nichts wird indiziert, was ein Nutzer nicht auch in der Oberfläche sehen dürfte.**
   Deaktivierte Seiten, Beiträge in Moderation, zensierte Beiträge, unveröffentlichte Entwürfe und
   Datensätze aus geschützten Tabellen bleiben draußen.
2. **Die Rechteprüfung entscheidet bei jeder Anfrage neu.** Der Index enthält zwar eine
   Rollenliste als Vorfilter, aber maßgeblich ist `ilAccess::checkAccess('read', …)` pro Treffer
   und pro Nutzer. Ein nachträglich entzogenes Leserecht wirkt sofort, ohne neuen Harvester-Lauf.
3. **Personennamen werden nicht indiziert.** Keine Autorinnen und Autoren von Forenbeiträgen oder
   Blogeinträgen, keine Kontaktdaten von Sitzungsleitungen, keine Abgaben, keine Stimmen, keine
   Umfrageantworten.

## Was jedes Objekt beiträgt

Jedes indizierte Objekt trägt zunächst denselben Kopf — unabhängig vom Typ:

| Feld | Beispiel |
|---|---|
| Titel | `AiConnect Testglossar` |
| Beschreibung | `Begriffe rund ums Backen` |
| Objektart | `glo` bzw. `Glossar` |
| Ablageort | `ILIAS > Magazin > Kurs Backen > AiConnect Testglossar` |
| Link | der Permalink des Objekts |
| Online/Offline | als Feld, nicht als Text |
| Rollen | als Vorfilter, siehe Regel 2 |

Alles Weitere hängt vom Typ ab.

## Die Objekttypen

„Eigene Dokumente" heißt: Das Objekt zerfällt in mehrere Treffer, die einzeln gefunden und
einzeln verlinkt werden — eine Wiki-Seite, ein Glossarbegriff, ein Forenthread.

### Behälter und Seiten

| Typ | Name | Was indiziert wird | Was nicht |
|---|---|---|---|
| `root`, `cat`, `crs`, `grp`, `fold` | Magazin, Kategorie, Kurs, Gruppe, Ordner | Kopf + Text der Objektseite | Mitgliederlisten, Einstellungen, Lernfortschritt |
| `copa` | Inhaltsseite | Kopf + Seitentext | — |

Aus einer Seite werden gelesen: Absätze samt Fettung, Kursivsetzung und Linktexten, Überschriften,
Aufzählungen, Tabellenzellen, Reiter- und Akkordeon-Beschriftungen, Tabellenüberschriften,
Bildunterschriften und Alternativtexte, Namen angehängter Dateien sowie eingebundene
Medienpool-Schnipsel. Nicht gelesen werden interne IDs, Zeitstempel und der Inhalt von
Seitenkomponenten-Plugins, sofern diese ihn nicht in ihren Eigenschaften ablegen.

### Inhalte mit eigenen Dokumenten

| Typ | Name | Was indiziert wird | Was nicht |
|---|---|---|---|
| `wiki` | Wiki | Kopf + Einleitung; **je Seite ein eigenes Dokument** mit Seitentitel und Text | — |
| `glo` | Glossar | Kopf; **je Begriff ein eigenes Dokument** mit Begriff und Definition | — |
| `lm` | ILIAS-Lernmodul | Kopf; **je Seite ein eigenes Dokument** mit Seitentitel und Text | Kapitel selbst (sie haben keinen Seiteninhalt) |
| `blog` | Blog | Kopf; **je veröffentlichtem Beitrag ein eigenes Dokument** mit Titel und Text | Entwürfe, nicht freigegebene Beiträge, **Autorennamen** |
| `frm` | Forum | Kopf + Forumsbeschreibung; **je Thread ein eigenes Dokument** mit Betreff und den Beiträgen, die alle Leser sehen dürfen | Beiträge in Moderation, zensierte Originaltexte, terminierte Beiträge, **Autorennamen**. Abschaltbar bis auf die Betreffzeilen |
| `dcl` | Datensammlung | Kopf + Tabellennamen, deren Beschreibungen und Spaltennamen; **je Datensatz ein eigenes Dokument** | Datensätze aus Tabellen mit „nur eigene Einträge", unsichtbaren oder zeitlich begrenzten Tabellen |

### Weitere Inhalte

| Typ | Name | Was indiziert wird | Was nicht |
|---|---|---|---|
| `file` | Datei | Kopf + Text aus PDF, Word (`.docx`), `.txt`, `.md` und anderem reinen Text | Bilder, Archive, Binärdateien und altes `.doc` — diese nur über Dateiname und Beschreibung |
| `sahs` | SCORM-Lernmodul | Kopf + Text aus den Dateien des Pakets | — |
| `lso` | Lernsequenz | Kopf + Einleitungsseite, Abstract, nummerierte Liste der Schritte, Abschlussseite | — |
| `webr` | Weblink-Sammlung | Kopf + Titel, Beschreibung und Ziel-URL jedes **aktiven** Links | deaktivierte Links; das Ziel interner Links (eine ID, keine URL) |
| `sess` | Sitzung | Kopf + Termin (als Datum und ausgeschrieben), Ort, Beschreibungstext | Name, E-Mail und Telefon der Sitzungsleitung |
| `exc` | Übung | Kopf + Aufgabenstellung und die Anweisungen der einzelnen Aufgaben | **Abgaben, immer** — weder Dateien noch Texte noch Namen |
| `book` | Buchungspool | Kopf + buchbare Objekte mit Beschreibung, Namen der Zeitpläne | Reservierungen, also wer wann gebucht hat |
| `prg` | Studienprogramm | Kopf + eigene Punktzahl und Liste der Module mit ihren Punkten | Module im Status *Entwurf*; Fristen, Gültigkeiten, Mail-Einstellungen und sonstige Konfiguration |
| `poll` | Abstimmung | Kopf + Frage und Antwortmöglichkeiten | **Stimmen** |
| `svy` | Umfrage | Kopf + Einleitungs- und Abschlusstext | **Fragen und Antworten, beides nie** |

### Nur auffindbar, mehr nicht

Diese drei Typen werden ausschließlich mit ihrem Kopf indiziert — Titel, Beschreibung, Objektart,
Ablageort. Vom Inhalt nichts, und dafür gibt es auch keinen Schalter:

| Typ | Name | Warum |
|---|---|---|
| `tst` | Test | Die Fragen kommen mit ihren richtigen Antworten. In einem Index, dessen Zweck es ist, Fragen zu beantworten, wäre das der Lösungsschlüssel. Das gilt auch für die Einleitungsseite, weil dort Material stehen kann |
| `qpl` | Fragenpool | Derselbe Grund, nur direkter — ein Fragenpool besteht aus nichts anderem |
| `chtr` | Chatraum | Nachrichten sind persönlich, flüchtig und selten ein Jahr später noch gesucht |

### Objekte von Repository-Plugins

Jedes aktive Repository-Object-Plugin bringt einen eigenen Objekttyp mit. Solche Objekte werden
mit ihrem Kopf indiziert, dazu die Objektseite, falls das Plugin eine registriert hat. Inhalt, den
ein Plugin in eigenen Tabellen hält, wird **nicht** indiziert — das Objekt bleibt über Titel,
Beschreibung und Ablageort auffindbar. Plugins müssen dafür nichts implementieren.

### Nicht indiziert

| Typ | Warum |
|---|---|
| `crsr`, `catr`, `grpr` | Verweise auf andere Objekte — sie würden dasselbe Objekt ein zweites Mal in den Index bringen und doppelte Treffer erzeugen |
| `mep` | Medienpool — kein Ort, den jemand ansteuert. Seine Schnipsel gelangen über die Seiten in den Index, die sie einbinden |
| `prtf` u. a. Arbeitsraum-Objekte | Liegen außerhalb des Rechtemodells, auf dem der Rollenvorfilter aufbaut |

## Was sich einstellen lässt

Unter *Administration » Plugins » AiConnect » Konfigurieren*:

| Einstellung | Wirkung |
|---|---|
| **Indizierte Objekttypen** | Mehrfachauswahl über alle Typen oben. Wird ein Typ abgewählt, wird er nicht nur nicht mehr eingelesen — alles bereits Indizierte dieses Typs wird beim nächsten Lauf aus dem Vektorspeicher entfernt |
| **Forenbeiträge indizieren** | Aus: Ein Forum bleibt mit seinen Thread-Betreffs auffindbar, der Text der Beiträge bleibt draußen |
| **Maximale Dateigröße** | Größere Dateien werden nur über Name und Beschreibung indiziert |
| **Maximale Zeichenzahl** | Obergrenze pro Dokument. Seit Sub-Dokumenten gilt sie je Seite, Begriff, Beitrag oder Datensatz, nicht mehr für ein ganzes Wiki |

Eine leere Typenauswahl bedeutet „nichts harvesten" und **löscht den Index nicht**. Dafür gibt es
die ausdrücklichen Aktionen *Index-Tabelle leeren* und *Vektor-Collection neu anlegen*.

## Offline und gelöscht

Ein **offline** geschaltetes Objekt bleibt im Index. Das ist Absicht: `ilAccess` verweigert es
zentral allen ohne Schreibrecht, sodass Autorinnen und Autoren es finden und sonst niemand.

Ein Objekt im **Papierkorb** verliert seine Einträge beim nächsten Lauf und bekommt sie beim
Wiederherstellen zurück. Ein **endgültig gelöschtes** Objekt wird von einem Aufräumlauf am Ende
jedes Harvester-Durchgangs entfernt, zusammen mit allem, dessen Typ nicht mehr indiziert wird.

## Personenbezogene Daten, die den Index nie berühren

Seit den eingebauten Tools kann der Chatbot vier Dinge beantworten, die **nicht** im Index
stehen und dort auch nicht hingehören: Datum und Uhrzeit, den eigenen Lernfortschritt, die eigenen
Kalendertermine und die eigenen ILIAS-Nachrichten. Der Index enthält Inhalte, die viele Menschen
teilen — diese vier Antworten gehören jeweils einer Person. Sie werden deshalb **bei der Frage**
gelesen und nicht vorher eingesammelt.

Für den Datenschutz sind drei Punkte entscheidend:

1. **Es wird nichts gespeichert.** Kein Lernfortschritt, kein Termin und keine Nachricht landet im
   Vektorspeicher, in der Index-Tabelle oder in einer anderen Tabelle dieses Plugins. Gelesen wird
   im Moment der Frage, verwendet wird es für die eine Antwort.
2. **Immer nur die fragende Person.** Es gibt keinen Parameter, mit dem das Modell nach jemand
   anderem fragen könnte. Beim Lernfortschritt werden zusätzlich die drei ILIAS-Einstellungen unter
   *Administration » Lernfortschritt* geprüft und jedes einzelne Objekt noch einmal gegen
   `ilAccess`; der Kalender zeigt genau das, was die Kalenderseite dieser Person zeigt; das Postfach
   ist auf die fragende Person festgeschrieben. Für nicht angemeldete Personen sind die drei
   persönlichen Tools abgeschaltet.
3. **Was zum KI-Anbieter geht.** Ruft das Modell ein Werkzeug auf, geht dessen Antwort als Text an
   den Anbieter — beim Postfach also Absender, Betreff und ein Auszug des Nachrichtentextes
   (höchstens 600 Zeichen je Nachricht). Wo über das interne Mailsystem Vertrauliches läuft, ist das
   der Punkt, an dem eine Entscheidung fällig ist.

Jedes der vier Tools lässt sich einzeln abschalten, unter
*Administration » Plugins » AiConnect » Konfigurieren » Tools*. Ohne Zutun sind alle
vier an.
