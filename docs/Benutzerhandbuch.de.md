# AiConnect – Benutzerhandbuch

Dieses Handbuch erklärt, was das Plugin **AiConnect** für ILIAS tut, was Nutzerinnen und Nutzer
davon zu sehen bekommen und wie es als Administratorin oder Administrator eingerichtet und
gepflegt wird. Es ersetzt keine der technischen Dokumente im Ordner `docs/` – es führt in sie ein
und verweist an den passenden Stellen darauf.

**Wer sollte was lesen?** Wer nur mit dem Chatbot einer anderen ILIAS-Anwendung spricht, braucht
nur den Abschnitt [Für Nutzerinnen und Nutzer](#für-nutzerinnen-und-nutzer). Wer AiConnect
installiert, konfiguriert oder betreut, liest zusätzlich
[Für Administratorinnen und Administratoren](#für-administratorinnen-und-administratoren).

---

## Inhaltsverzeichnis

1. [Was AiConnect ist – und was nicht](#was-aiconnect-ist--und-was-nicht)
2. [Grundbegriffe in Kürze](#grundbegriffe-in-kürze)
3. [Für Nutzerinnen und Nutzer](#für-nutzerinnen-und-nutzer)
4. [Für Administratorinnen und Administratoren](#für-administratorinnen-und-administratoren)
5. [Weiterführende Dokumente](#weiterführende-dokumente)

---

## Was AiConnect ist – und was nicht

AiConnect ist das **Fundament** für KI-Funktionen in dieser ILIAS-Installation. Es stellt eine
Verbindung zu einer KI-Plattform mit Sprach- und Embedding-Modellen und zu einer Vektor-Datenbank
(Qdrant) bereit, verwaltet die dafür nötigen Zugangsdaten und zählt für jede Person mit, wie viele
Tokens sie verbraucht hat.

**AiConnect hat keine eigene Chat-Oberfläche.** Es ist die Maschine im Keller, nicht das Schaufenster.
Andere ILIAS-Plugins – zum Beispiel ein Chatbot, der irgendwo als Kachel oder Seitenleiste
erscheint – nutzen AiConnect, um Fragen an das Sprachmodell zu stellen, dabei in den Inhalten dieser
Plattform zu suchen, Inhalte wie Texte oder Bilder erzeugen zu lassen (siehe
[Inhalte erzeugen lassen](#inhalte-erzeugen-lassen)) und den Verbrauch korrekt zu verbuchen. Ohne ein solches zweites Plugin ist von
AiConnect im laufenden Betrieb kaum etwas zu sehen – mit zwei Ausnahmen, die dieses Handbuch erklärt:
dem Tab **KI-Nutzung** im eigenen Profil und den sechs eingebauten Fähigkeiten, die *jeder* auf
AiConnect aufsetzende Chatbot automatisch mitbringt.

Drei Dinge, die AiConnect im Hintergrund erledigt:

- **Es durchsucht diese ILIAS-Installation.** Ein sogenannter *Harvester* liest regelmäßig die
  Inhalte, auf die er Zugriff bekommen soll – Kurse, Wikis, Glossare, Dateien, Foren und mehr – und
  legt sie durchsuchbar in einer Vektor-Datenbank ab. Das ist die Grundlage jeder inhaltlichen
  Antwort, die ein Chatbot über diese Plattform gibt. Andere Plugins können diesen Index auch
  **direkt durchsuchen**, ganz ohne Sprachmodell – etwa für ein eigenes Suchfeld mit Trefferliste
  (siehe [Direkte Suche für andere Plugins](#direkte-suche-für-andere-plugins)).
- **Es rechnet mit dem Sprachmodell und behält den Überblick über die Kosten.** Jede Anfrage wird
  mit Modell, Zeitpunkt, aufrufendem Plugin und Tokenzahl protokolliert, gegen ein monatliches (und
  optional wöchentliches) Budget pro Person geprüft und in einer Administrationsübersicht
  ausgewertet.
- **Es gibt dem Sprachmodell zusätzliche Werkzeuge in die Hand** – von der Ähnlichkeitssuche über
  die Inhalte bis zu sechs eingebauten Fähigkeiten, die etwas über die fragende Person selbst oder
  über die Uhrzeit wissen, plus beliebig vielen extern angebundenen MCP-Servern.

---

## Grundbegriffe in Kürze

| Begriff | Bedeutung hier |
|---|---|
| **Token** | Die Zähleinheit, in der Sprachmodelle abrechnen. Ein Token entspricht grob drei bis vier Schriftzeichen. Gezählt wird alles, was die KI liest und schreibt – Frage, mitgelieferter Kontext und Antwort zusammen. |
| **Embedding** | Eine Umrechnung von Text in einen Vektor aus Zahlen, der die Bedeutung des Textes so einfängt, dass ähnliche Inhalte nahe beieinander liegen. Jeder indizierte Textabschnitt bekommt so ein Embedding, jede Suchanfrage ebenfalls – gesucht wird dann nach Nähe, nicht nach exakten Wörtern. |
| **Vektorsuche / Ähnlichkeitssuche** | Die Suche über diese Embeddings. AiConnect kombiniert sie mit einer klassischen Wortsuche (Zeichen-Trigramme), damit auch ein Suchbegriff, der nur wörtlich vorkommt, gefunden wird. |
| **Qdrant** | Die Datenbank, in der die Embeddings liegen – die *Vektor-Collection*. Sie ist von der ILIAS-Datenbank getrennt und läuft als eigener Dienst. |
| **Harvester** | Der Teil von AiConnect, der ILIAS-Objekte einliest, in Textabschnitte zerlegt und in Qdrant schreibt. Läuft als Cron-Job. |
| **Tool** | Eine Fähigkeit, die das Sprachmodell bei Bedarf selbst aufruft, statt nur mit seinem Trainingswissen zu antworten – etwa "durchsuche die Plattform" oder "wie spät ist es". |
| **MCP-Server** | Ein Dienst außerhalb von ILIAS, der der KI eigene, fachspezifische Tools anbietet, zum Beispiel eine Abfrage in einem externen Fachverfahren. |
| **RAG** *(Retrieval-Augmented Generation)* | Das Prinzip hinter der inhaltlichen Suche: Statt zu raten, sucht das Modell zuerst passende Textausschnitte und antwortet dann auf deren Grundlage. |

---

## Für Nutzerinnen und Nutzer

Dieser Abschnitt beschreibt, was passiert, wenn eine Person mit einem Chatbot spricht, der auf
AiConnect aufsetzt – unabhängig davon, in welchem ILIAS-Plugin dieser Chatbot tatsächlich
untergebracht ist.

### Was der Assistent beantworten kann

**Fragen zu den Inhalten der Plattform.** Der Assistent durchsucht Kurse, Gruppen, Wikis, Glossare,
Lernmodule, Dateien, Foren, Datensammlungen und weitere Objekttypen und antwortet auf Grundlage
dessen, was er dabei findet – mit Angabe der Quelle und einem Link, der direkt zur passenden Stelle
führt (bei einer Wiki-Seite zur Seite selbst, nicht nur zum Wiki). Findet er nichts Passendes, sagt
er das, statt zu raten.

Wichtig dabei: **der Assistent zeigt nur, was die fragende Person ohnehin lesen dürfte.** Jeder
Treffer wird gegen die ILIAS-Rechteverwaltung geprüft – und zwar bei jeder einzelnen Anfrage neu,
nicht nur einmal beim Einlesen. Wird einer Person nachträglich das Leserecht entzogen, verschwindet
der betroffene Inhalt aus ihren Antworten, ohne dass irgendetwas neu eingelesen werden müsste. Was
in diesen Index überhaupt hineingelesen wird – und was bewusst draußen bleibt, etwa Testfragen,
Umfrageantworten oder Autorennamen – ist unter [Was landet im Index?](#was-landet-im-index) genauer
beschrieben.

**Sechs eingebaute Fähigkeiten, die nichts mit der Ähnlichkeitssuche zu tun haben.** Diese
beantworten Dinge, die nicht in der durchsuchbaren Ablage stehen und dort auch nicht hingehören,
weil sie sich von Tag zu Tag ändern oder nur eine einzelne Person betreffen:

| Fähigkeit | Beantwortet | Beispiel-Frage |
|---|---|---|
| **Datum und Uhrzeit** | Das aktuelle Datum, die Uhrzeit, den Wochentag und die Kalenderwoche in der eigenen Zeitzone. | „Welches Datum haben wir heute?" |
| **Eigener Lernfortschritt** | Welche Kurse, Lernmodule, Tests und anderen Objekte man nicht begonnen, in Bearbeitung, abgeschlossen oder nicht bestanden hat. | „Was habe ich noch offen?" |
| **Eigene Kalendertermine** | Termine aus dem eigenen Kalender – persönliche Termine, Kurs- und Gruppentermine, Sitzungen, Übungsfristen – rund um heute. | „Wann ist mein nächster Termin?" |
| **Eigene ILIAS-Mails durchsuchen** | Nachrichten im eigenen ILIAS-Postfach, nach einem Stichwort in Betreff oder Text. | „Was hat mir mein Tutor geschrieben?" |
| **Was ansteht – Fristen und Zeiträume** | Offene Aufgaben mit Frist, bald beginnende oder endende Verfügbarkeitszeiträume, Prüfungszeiträume von Tests – auch bereits abgelaufene, als solche gekennzeichnet. | „Welchen Test muss ich heute schreiben?" |
| **Seiten und Administrationsseiten finden** | Die passende Seite dieser ILIAS-Installation samt Link – Einträge des eigenen Hauptmenüs und, für Administratorinnen und Administratoren, Seiten der Administration. | „Wo finde ich meine Notizen?", „Wo stelle ich die Volltextsuche ein?" |

Zu diesen sechs Fähigkeiten gibt es drei Dinge, die für den Umgang mit ihnen wichtig sind:

1. **Sie beantworten ausschließlich Fragen über die fragende Person selbst.** Es gibt keine
   Möglichkeit, den Assistenten nach dem Lernfortschritt, dem Kalender oder den Nachrichten einer
   anderen Person zu fragen – er sagt in diesem Fall offen, dass er das nicht kann.
2. **Sie zeigen genau das, was man auch in der ILIAS-Oberfläche selbst sähe** – nicht mehr. Ein im
   eigenen Kalender ausgeblendeter Kalender bleibt auch beim Assistenten ausgeblendet; eine
   Administrationsseite wird nur genannt, wenn die eigene Rolle wirklich Zugriff darauf hat; beim
   Lernfortschritt gelten dieselben Datenschutz-Einstellungen wie auf der Lernfortschritts-Seite
   selbst.
3. **Nicht angemeldete Gäste bekommen nur Datum und Uhrzeit sowie die Seitensuche** – die vier
   übrigen Fähigkeiten ergeben für einen Gastzugang keinen Sinn und sind für ihn nicht verfügbar.

Eine Installation kann jede dieser sechs Fähigkeiten einzeln abschalten; ist eine davon aus, sagt
der Assistent das offen, statt zu raten oder eine Antwort zu erfinden.

**Und, wo eingerichtet: Werkzeuge externer Systeme (MCP-Server).** Manche Installationen binden
zusätzliche, fachspezifische Auskünfte an, etwa eine Suche im Kursangebot einer übergeordneten
Organisation. Diese Werkzeuge verhalten sich wie die eingebauten – der Assistent nennt sie nur,
wenn die eigene Rolle dafür zugelassen ist – haben aber kein eigenes ILIAS-Rechtemodell: Was ein
solcher externer Dienst zurückgibt, bekommt die fragende Person ungeprüft. Eine Administration, die
so etwas einrichtet, sollte das wissen und entsprechend kommunizieren.

### Was der Assistent nicht kann und nicht darf

- Er nennt **keine Namen** von Autorinnen und Autoren von Forenbeiträgen, Blogeinträgen oder
  Sitzungsleitungen – diese werden gar nicht erst eingelesen.
- Er verrät **nichts aus Tests, Fragenpools oder Chatraum-Verläufen** – diese drei Typen sind nur
  über ihren Titel auffindbar, ihr Inhalt landet nie im Index, ohne Ausnahme und ohne Schalter dafür.
- Er zeigt **nichts, was die fragende Person nicht lesen dürfte** – weder aus dem durchsuchbaren
  Bestand noch aus den sechs persönlichen Fähigkeiten.
- Er weiß **nichts über andere Personen** – kein Lernfortschritt, kein Termin, keine Nachricht wird
  je für jemand anderen als die fragende Person abgefragt.

### Der eigene Verbrauch: Profil » KI-Nutzung

Jede Anfrage an das Sprachmodell verbraucht Tokens, und jede Person hat dafür ein **Budget** –
mindestens ein monatliches, optional zusätzlich ein wöchentliches, das ein fester Anteil des
Monatsbudgets ist (zum Beispiel 30 % von 20.000 Tokens im Monat, also 6.000 Tokens pro Woche). Die
Woche läuft dabei von Montag bis Sonntag; beide Grenzen müssen für jede Anfrage eingehalten sein.

Unter **Einstellungen » Profil » KI-Nutzung** sieht jede Person ihren eigenen Verbrauch:

- **Diese Woche** und **Dieser Monat**, nebeneinander, jeweils mit Zeitraum, Verbrauch, Limit und
  verbleibendem Rest. Ist kein Wochenlimit eingerichtet, erscheint nur der Monatsbalken über die
  volle Breite.
- Ein Hinweis, sobald ein Budget aufgebraucht ist: *„Ihr Monatsbudget ist aufgebraucht. Ab dem
  ersten Tag des nächsten Monats stehen Ihnen wieder Tokens zur Verfügung."* beziehungsweise, für
  die Woche, mit dem Hinweis auf den kommenden Montag – und dem Zusatz, dass das Monatsbudget davon
  unberührt bleibt.
- Der erklärende Hinweistext: *„Ein Token entspricht grob drei bis vier Schriftzeichen. Gezählt
  wird, was die KI liest und schreibt – Ihre Frage, der mitgelieferte Kontext und die Antwort
  zusammen."* Die Werte werden nach jeder Anfrage fortgeschrieben; eine gerade erst gestellte Frage
  kann darin noch fehlen.

Antwortet der Assistent plötzlich nicht mehr, lohnt zuerst der Blick in diesen Tab: Er sagt genau,
ob die Woche oder der Monat der Grund ist.

Wer Bilder erzeugen darf (siehe [Reiter „Bildgenerierung"](#reiter-bildgenerierung)), sieht hier
einen dritten Balken, **Bilder diesen Monat**. Bilder werden in Bildern gezählt, nicht in Tokens,
und belasten das Token-Budget nicht. Wer keine Bilder erzeugen darf, sieht diesen Balken nicht.

---

## Für Administratorinnen und Administratoren

### Voraussetzungen

- Eine laufende **Qdrant**-Instanz (ab Version 1.10 lauffähig, empfohlen und getestet: 1.19.x), mit
  gesetztem API-Key. Details, auch zum Betrieb per Docker, stehen im
  [README](../README.md#-qdrant).
- Eine **KI-Plattform mit OpenAI-kompatibler Schnittstelle** (`/v1/chat/completions` und
  `/v1/embeddings`) und ein API-Key dafür. Welche Plattform das ist, legt die Schlüsseldatei fest;
  im Plugin ist kein Anbieter fest eingebaut.
- Composer-Abhängigkeiten installiert (`composer install` im Plugin-Verzeichnis, danach
  `composer dump-autoload` im ILIAS-Wurzelverzeichnis).
- Eine **Schlüsseldatei** `<Datenverzeichnis des Mandanten>/AiConnect/.env` mit der Adresse der
  Plattform und den API-Keys – siehe [Die Schlüsseldatei](#die-schlüsseldatei). Ohne sie meldet
  sich das Plugin als inaktiv.

### Installation und Aktivierung

1. Das Plugin nach `Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/AiConnect`
   einspielen (siehe [README](../README.md#-installation) für die genauen Kommandos).
2. Als Administratorin oder Administrator anmelden und zu
   *Administration » ILIAS erweitern » Plugins* wechseln.
3. AiConnect auswählen, dann *Aktionen » Installieren* und anschließend *Aktionen » Aktivieren*.
4. Die Schlüsseldatei anlegen – siehe [Die Schlüsseldatei](#die-schlüsseldatei). Sie wird **nicht**
   über die Oberfläche eingetragen; der Reiter *Plattform und Modell* zeigt nur an, ob sie gefunden
   und gelesen werden konnte.
5. Unter *Administration » Plugins » AiConnect » Konfigurieren* die übrigen Einstellungen eintragen
   (siehe unten) und speichern.
6. Die beiden Cron-Jobs **AiConnect - DataHarvester** und **AiConnect - DataHarvester (event
   queue)** unter *Administration » Hintergrundaufgaben* aktivieren (siehe
   [Der Harvester und die Cron-Jobs](#der-harvester-und-die-cron-jobs)).

Nach jeder Änderung an `plugin.xml` oder nach dem Hinzufügen einer neuen PHP-Klasse ist im
ILIAS-Wurzelverzeichnis `composer dump-autoload` nötig, damit ILIAS die Änderung überhaupt findet.
Nach dem Hinzufügen einer neuen Sprachvariable ist zusätzlich
*Administration » Plugins » AiConnect » Aktionen » Sprachen neu laden* auszuführen – sonst
erscheint an der Stelle nur der rohe Schlüssel, etwa `-profile_usage_tab-`.

### Die Schlüsseldatei

Die Adresse der KI-Plattform, ihr API-Standard und die beiden API-Keys stehen **nicht in der
Datenbank**, sondern in einer Datei auf dem Server:

```
<Datenverzeichnis des Mandanten>/AiConnect/.env
```

Das Datenverzeichnis steht in `ilias.ini.php` unter `[clients] datadir`, der Mandant ist der
Client-Ordner darin – typischerweise also etwa `/var/iliasdata/default/AiConnect/.env`. Die Datei
liegt damit außerhalb des Webverzeichnisses und ist über den Browser nicht erreichbar.

Inhalt:

```
AICONNECT_PLATFORM_API="openai_compatible"
AICONNECT_PLATFORM_BASE_URL="<Adresse der KI-Plattform, z. B. https://plattform.example.org>"
AICONNECT_PLATFORM_API_KEY="<API-Key der KI-Plattform>"
AICONNECT_STORE_API_KEY="<API-Key der Qdrant-Instanz>"
```

Eine kommentierte Vorlage liegt dem Plugin bei: `docs/env.example`.

| Eintrag | Pflicht | Bedeutung |
|---|---|---|
| `AICONNECT_PLATFORM_API` | nein | Der API-Standard, den die Plattform spricht. Erlaubt ist derzeit nur `openai_compatible` – jede Plattform mit OpenAI-kompatiblem `/v1/chat/completions` und `/v1/embeddings`. Fehlt die Zeile, gilt `openai_compatible`. Groß-/Kleinschreibung und Leerzeichen am Rand spielen keine Rolle; Abkürzungen wie `openai` werden **nicht** erkannt. Ein unbekannter Wert wird im Reiter *Plattform und Modell* zusammen mit den erlaubten Werten gemeldet. |
| `AICONNECT_PLATFORM_BASE_URL` | **ja** | Die Adresse der Plattform, mit `http://` oder `https://`. Ein angehängtes `/v1` ist erlaubt und wird ignoriert. Eine voreingestellte Adresse gibt es bewusst nicht. |
| `AICONNECT_PLATFORM_API_KEY` | **ja** | Der API-Key der Plattform. |
| `AICONNECT_STORE_API_KEY` | nein | Der API-Key der Qdrant-Instanz. Ohne ihn sind Ähnlichkeitssuche und Harvester abgeschaltet. |

Anschließend die Rechte setzen, damit nur der Webserver und der Cron-Benutzer sie lesen können:

```
chmod 600 /var/iliasdata/default/AiConnect/.env
```

**Warum eine Datei und nicht die Konfigurationsmaske?** Ein API-Key ist ein Zugangsschlüssel im
Klartext. In der Datenbank steckt er in jedem Datenbank-Abzug, in jeder Replik und in jeder Kopie,
die jemand zum Nachstellen eines Fehlers gezogen hat – und niemand tauscht den Schlüssel danach
aus, weil nichts darauf hinweist. Eine einzelne Datei lässt sich mit `chmod 600` schützen, vom
Backup ausnehmen oder darin verschlüsseln.

Adresse und API-Standard sind kein Geheimnis, stehen aber aus einem anderen Grund in derselben
Datei: Wer die Adresse ändern kann, kann den Schlüssel und alle Anfragen der Nutzerinnen und Nutzer
an einen anderen Server schicken. Das soll nur entscheiden, wer den Server betreibt – nicht, wer
die Plugin-Konfiguration bedienen darf.

Zu wissen ist dazu noch:

- Die Datei wird bei **jedem Aufruf neu gelesen**. Ein ausgetauschter Schlüssel wirkt sofort, ein
  Neustart ist nicht nötig.
- **Auch der Cron-Benutzer muss sie lesen dürfen.** Laufen Webserver und Cron unter demselben
  Konto – der Normalfall – sagt die Anzeige im Reiter bereits alles, denn sie läuft unter genau
  diesem Konto. Sind es zwei verschiedene Benutzer und nur der Cron-Benutzer darf nicht lesen,
  sieht in der Oberfläche alles in Ordnung aus, der Harvester indiziert aber nichts. Prüfen lässt
  sich das nur auf der Kommandozeile, als dieser Benutzer:
  `sudo -u <Cron-Benutzer> php public/Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/AiConnect/tests/Manual/secrets.php`.
- **Ohne `AICONNECT_PLATFORM_BASE_URL` oder `AICONNECT_PLATFORM_API_KEY`, oder mit einem
  unbekannten `AICONNECT_PLATFORM_API`, meldet sich das Plugin als inaktiv** – dann erscheint auch
  der Profil-Tab „KI-Nutzung" nicht. Fehlt nur `AICONNECT_STORE_API_KEY`, arbeitet alles außer
  Ähnlichkeitssuche und Harvester normal weiter.
- Der Reiter *Plattform und Modell* zeigt oben an, wo die Datei erwartet wird, ob sie gelesen werden
  konnte, welche Einträge angekommen sind und ob die Datei für alle Benutzer des Servers lesbar ist.
  Adresse und API-Standard werden im Klartext angezeigt, **ein Schlüssel nie**.

#### Umstieg von einer älteren Version

**Seit der Version mit konfigurierbarer Plattform** muss in einer bestehenden Schlüsseldatei die
Zeile `AICONNECT_PLATFORM_BASE_URL` ergänzt werden – bis dahin meldet sich das Plugin als inaktiv,
und der Reiter *Plattform und Modell* sagt, welche Zeile fehlt. Einzutragen ist die Adresse der bisher genutzten
Plattform, z. B. `AICONNECT_PLATFORM_BASE_URL="https://plattform.example.org"`. Die gewählten
Modelle bleiben erhalten; ihre Bezeichnung verliert lediglich das vorangestellte Präfix des
Anbieters (etwa „Anbieter: ").

**Die Schlüssel aus der Datenbank:**

Ältere Installationen hatten beide Schlüssel in der Konfigurationsmaske und damit in der Datenbank.
Es wird **nichts automatisch übernommen**. Nach dem Update meldet der Reiter *Plattform und Modell*,
dass noch Schlüssel in der Datenbank stehen, und stellt oben den Knopf *Schlüssel aus der Datenbank
löschen* bereit.

Die alten Werte werden dabei **nicht angezeigt** – eine dargestellte Seite wird über die Schulter
mitgelesen, vom Browser zwischengespeichert und landet in Bildschirmfotos. Wer den Schlüssel nicht
ohnehin noch hat, findet ihn in der Datenbank: Tabelle `settings`, Modul `ilAiConnectPlugin`,
Zeilen `platform_api_key` und `store_api_key`.

Vorgehen also: Werte in die Datei übernehmen, Seite neu laden, prüfen dass beide Variablen als
„gesetzt" gemeldet werden – und danach den Knopf drücken. Solange die Schlüssel in der Datenbank
stehen, stehen sie auch in jedem Abzug davon.

### Die Konfiguration im Detail

Die Konfiguration unter *Administration » Plugins » AiConnect » Konfigurieren* ist in **sechs
Reiter** aufgeteilt, jeder mit eigenem Speichern-Knopf: **Plattform und Modell**, **Suche und
Index**, **Tools**, **Bildgenerierung**, **MCP** und **Token Verbrauch**.

#### Reiter „Plattform und Modell"

Über der Tabelle steht der Zustand der [Schlüsseldatei](#die-schlüsseldatei). Adresse und
API-Key werden hier nicht eingetragen.

Darunter steht der Bereich **Modellkatalog**. Welche Modelle die Plattform anbietet, fragt AiConnect
nur ab, wenn jemand auf **Modellkatalog abrufen** klickt – nie während einer Chat-Anfrage. Der
Bereich zeigt, wann zuletzt abgerufen wurde, wie viele Modelle die Plattform gemeldet hat und, falls
der letzte Abruf fehlschlug, warum. Ein fehlgeschlagener Abruf lässt den bisherigen Katalog stehen.

- **Vor dem ersten Abruf** sind *Large Language Model* und *Embeddings Model* Textfelder: die
  Modell-ID wird so eingetragen, wie die Plattform sie in ihrer Dokumentation nennt. Das ist auch
  der Weg für Plattformen, die keine Modellliste anbieten.
- **Nach dem Abruf** sind es Auswahllisten. Ob ein Modell ein Sprach- oder ein Embedding-Modell ist,
  meldet die Plattform nicht – AiConnect schließt es aus dem Namen und bietet in jeder Auswahl nur
  die passenden Modelle an. Bildmodelle und Modelle für Sprache, Moderation oder Reranking stehen in
  keiner der beiden Listen. Fehlt ein Modell, das die Plattform anbietet, in der passenden Liste, ist
  es falsch eingeordnet worden – das lässt sich nur im Plugin selbst beheben.
- **Wird die Adresse in der Schlüsseldatei geändert**, merkt AiConnect, dass der Katalog von der
  alten Plattform stammt, und verwendet ihn nicht mehr. Der Reiter zeigt eine Fehlermeldung mit dem
  Knopf *Modellkatalog abrufen*; bis dahin gehen die eingestellten Modelle unverändert an die neue
  Plattform. Danach die Modellauswahl prüfen.
  Ändert sich dabei das Embeddings-Modell, muss der Index neu aufgebaut werden.
- Steht ein gespeichertes Modell nicht mehr im Katalog, bleibt es mit dem Zusatz „(nicht im
  Modellkatalog)" ausgewählt und wird beim Speichern nicht überschrieben. Das **Sprachmodell**
  ersetzt AiConnect dann bei der nächsten Anfrage selbst durch das erste verbliebene; das
  **Embeddings-Modell** nie, denn ein anderes Embeddings-Modell macht den ganzen Index unbrauchbar.

| Feld | Bedeutung |
|---|---|
| **Large Language Model** | Das Sprachmodell für Chat-Anfragen. Zur Wahl stehen die Sprachmodelle aus dem Modellkatalog der Plattform; Preise und Eigenschaften stehen in der Dokumentation der Plattform. |
| **Embeddings Model** | Das Modell, das Text in Vektoren umrechnet. **Wichtig:** AiConnect legt die Qdrant-Collection fest mit 1024 Dimensionen an. Das Embeddings-Modell muss deshalb Vektoren mit genau 1024 Dimensionen liefern; ein Modell mit anderer Dimensionszahl lässt sich nicht verwenden, auch nicht mit einer neu angelegten Collection. Ein Wechsel bedeutet in jedem Fall: alle Objekte müssen neu indiziert werden. |
| **Max. Token** | Die maximale Zahl an Ausgabe-Tokens pro Antwort. |
| **System Prompt** | Die Rolle, die das Sprachmodell einnimmt – bei jeder Anfrage mitgeschickt. Ein empfohlener Text liegt bei; er ist genau auf das Antwortformat der Ähnlichkeitssuche zugeschnitten (siehe unten) und erwähnt ausdrücklich die sechs eingebauten Fähigkeiten. Er lässt sich an Tonfall und Fachgebiet der Installation anpassen; die Regeln zu Quellenangabe, Link und „nichts erfinden" sollten dabei stehen bleiben. |
| **Monatliches Token Budget pro Benutzer** | Wie viele Tokens eine Person pro Kalendermonat verbrauchen darf. 0 bedeutet: keine KI-Anfragen möglich. Der Zähler beginnt am Monatsersten neu bei 0. |
| **Zusätzliches Wochenlimit pro Benutzer** | Optional. Begrenzt zusätzlich, welcher **Anteil** des Monatsbudgets innerhalb einer Kalenderwoche (Montag bis Sonntag) verbraucht werden darf. Ersetzt das Monatslimit nicht – eine Anfrage muss beide Grenzen einhalten – und wird immer aus dem aktuellen Monatsbudget berechnet, passt sich also automatisch an, wenn dieses geändert wird. |
| **Anteil des Monatsbudgets pro Woche (%)** | Der Prozentsatz für das Wochenlimit, z. B. 30 %. Muss innerhalb eines vorgegebenen Bereichs liegen; ein Wert außerhalb wird mit Begründung abgelehnt. |
| **Gesamtes monatliches Token Limit** | Eine Obergrenze für die ganze Installation, unabhängig von den Limits einzelner Personen – zählt nur den Sprachmodell-Verbrauch, nicht das Einlesen von Inhalten. |

Ein Modellwechsel beim Embeddings-Modell und jede Einstellung, die die Vektor-Collection betrifft,
gehört inhaltlich zum nächsten Reiter – siehe dort die Aktion *Vektor-Collection neu anlegen*.

##### Inhalte erzeugen lassen

Andere Plugins können das Sprachmodell nicht nur frei antworten lassen, sondern auch **Inhalte in
einer festen Form** erzeugen lassen – zum Beispiel eine Seite mit Titel, Kurztext und Abschnitten
oder die Fragen für einen Test. Das Plugin gibt dazu die gewünschte Struktur vor; AiConnect bittet
das Modell um eine Antwort in genau dieser Form und prüft sie, bevor das Plugin sie weiterverarbeitet.
Für den Betrieb ist Folgendes wichtig:

- **Es ist eine normale Anfrage an das Sprachmodell.** Sie läuft über das oben eingestellte
  *Large Language Model*, zählt gegen das monatliche und gegebenenfalls das wöchentliche Budget der
  Person, die sie auslöst, sowie gegen das gesamte Monatslimit, und erscheint im Reiter
  *Token Verbrauch* unter dem aufrufenden Plugin. Das ist der Unterschied zur
  [direkten Suche](#direkte-suche-für-andere-plugins), die nur Embedding-Tokens kostet.
- **Keine Garantie für die Form.** Die Struktur wird dem Modell als Anweisung mitgegeben, aber vom
  Anbieter nicht erzwungen. Passt eine Antwort einmal nicht, bekommt das Plugin eine Fehlermeldung
  statt eines halb gefüllten Ergebnisses und kann es erneut versuchen. Die verbrauchten Tokens
  werden trotzdem verbucht.
- **AiConnect legt selbst nichts in ILIAS an.** Es liefert nur den erzeugten Inhalt. Ob und wo
  daraus eine Seite, ein Test oder etwas anderes wird, entscheidet das aufrufende Plugin – und
  damit auch, welche Rechte dafür nötig sind.
- **Bilder** werden über einen eigenen Weg erzeugt, mit eigenen Grenzen und Rollen – siehe
  [Reiter „Bildgenerierung"](#reiter-bildgenerierung).

Wie ein Plugin das einbindet, beschreibt die [API-Dokumentation](API_DOCUMENTATION.md) im Abschnitt
*Structured Output*.

#### Reiter „Suche und Index"

Dieser Reiter bündelt alles, was den Vektorspeicher und den Harvester betrifft. Der API-Key von
Qdrant steht nicht hier, sondern als `AICONNECT_STORE_API_KEY` in der
[Schlüsseldatei](#die-schlüsseldatei); ist die Ähnlichkeitssuche eingeschaltet und der Schlüssel
fehlt, sagt der Reiter das oben.

| Feld | Bedeutung |
|---|---|
| **ILIAS Ähnlichkeitssuche aktivieren** | Schaltet die Vektorsuche für alle darauf aufsetzenden Plugins ein oder aus. |
| **Host** | Die Adresse der Qdrant-Instanz, z. B. `http://qdrant:6333` innerhalb eines Docker-Netzwerks. |
| **Chunk Size** | Die Größe der Textabschnitte, in die ein Objekt beim Einlesen zerlegt wird. |
| **Indizierte Objekttypen** | Mehrfachauswahl, welche ILIAS-Objekttypen der Harvester überhaupt einliest. Wird ein Typ abgewählt, wird er nicht nur nicht mehr eingelesen – **alles bereits Indizierte dieses Typs wird beim nächsten Lauf aus dem Vektorspeicher entfernt.** Solange hier noch nie etwas gespeichert wurde, gilt: alle Typen werden eingelesen. Eine **leere** Auswahl bedeutet „nichts mehr einlesen", **löscht aber nicht** den vorhandenen Index. |
| **Forenbeiträge indizieren** | Ist die Option aus, bleibt ein Forum über Titel und Thread-Betreffs auffindbar, der Text der Beiträge steht dann aber nicht im Index. Die Verfasser werden in jedem Fall nie indiziert. |
| **Max. Dateigröße für Inhaltsextraktion (MB)** | Dateien über dieser Größe werden nicht gelesen, sondern nur über Titel und Beschreibung indiziert – zum Schutz vor Speicherproblemen bei einer einzelnen großen Datei. 0 = kein Limit. |
| **Max. Inhaltsgröße pro Objekt (Zeichen)** | Obergrenze für den Text, der pro Dokument gesammelt wird (Faustregel: 2.000–3.000 Zeichen pro Buchseite). Gilt seit der Aufteilung großer Objekte in Unterdokumente je Seite, Begriff, Beitrag oder Datensatz – nicht mehr für ein ganzes Wiki auf einmal. 0 = kein Limit. |
| **Prompt für Ähnlichkeitssuche** | **Keine Anweisung an den Chatbot**, sondern die Beschreibung des Werkzeugs „Ähnlichkeitssuche" für das Sprachmodell – sie entscheidet, *wann* das Modell überhaupt sucht. Bleibt sie leer, sieht das Modell ein Werkzeug ohne Beschreibung und ruft es unzuverlässig auf. Ein empfohlener Text liegt bei. |

Zwei Administrationsaktionen liegen auf diesem Reiter, beide mit Rückfrage:

- **Index-Tabelle leeren** – entfernt alle Buchhaltungsdaten des Harvesters; beim nächsten
  Cron-Lauf wird jedes Objekt als neu erkannt und komplett neu eingelesen. Nützlich, um einen
  vollständigen Neustart zu erzwingen, ohne die Vektor-Collection selbst anzufassen.
- **Vektor-Collection neu anlegen** – löscht die Collection und legt sie im aktuellen Schema neu
  an; die Index-Tabelle wird im selben Schritt geleert. Das ist der einzige Weg, eine
  **Schema-Änderung** wirksam zu machen (etwa ein neues Embeddings-Modell mit anderer
  Dimensionszahl oder ein neues Vektorfeld) – Qdrant kann einer Collection mit vorhandenen Punkten
  kein Feld nachträglich hinzufügen. Danach müssen alle Inhalte neu eingebettet werden, was Tokens
  kostet und Zeit braucht.

##### Direkte Suche für andere Plugins

Die Ähnlichkeitssuche steht nicht nur dem Sprachmodell als Tool zur Verfügung. Andere Plugins
können den Index auch **direkt** abfragen – zum Beispiel für ein Suchfeld mit klassischer
Trefferliste. Dabei wird kein Sprachmodell aufgerufen; die Anfrage geht über AiConnect unmittelbar
an Qdrant. Für den Betrieb ist Folgendes wichtig:

- **Immer hybrid.** Jede Suche läuft zugleich über die Bedeutung (Embedding) und über die
  Zeichenfolge (Trigramme); Qdrant führt beide Ergebnislisten zusammen. Dadurch werden auch
  Wortteile gefunden, etwa ein Begriff mitten in einem zusammengesetzten Wort.
- **Dieselben Rechte wie überall.** Jeder Treffer wird bei jeder Anfrage gegen die
  ILIAS-Rechteverwaltung geprüft. Was eine Person nicht lesen darf, taucht in ihrer Trefferliste
  nicht auf.
- **Geringe Kosten.** Es fallen nur die Embedding-Tokens für den Suchbegriff an. Sie werden im
  Reiter *Token Verbrauch* dem aufrufenden Plugin zugeschrieben und **nicht** auf das persönliche
  Budget der suchenden Person angerechnet. Ist in der ILIAS-Cache-Konfiguration ein gemeinsamer
  Cache eingerichtet, wird derselbe Suchbegriff für 15 Minuten nicht erneut berechnet.
- **Ein Schalter für alles.** Ist *ILIAS Ähnlichkeitssuche aktivieren* aus oder fehlt eine nötige
  Einstellung, blenden solche Plugins ihre Suche aus, statt einen Fehler zu zeigen.

Wie ein Plugin die Suche einbindet, beschreibt die
[API-Dokumentation](API_DOCUMENTATION.md).

#### Reiter „Tools"

Hier lassen sich die sechs eingebauten Fähigkeiten (siehe
[Für Nutzerinnen und Nutzer](#was-der-assistent-beantworten-kann)) einzeln ein- und ausschalten.
Ohne Zutun sind **alle sechs an** – eine Installation, die vor ihrer Einführung schon lief, bekommt
sie automatisch dazu, weil eine fehlende Einstellung als „an" gilt.

Jedes aktive Tool wird dem Sprachmodell bei **jeder** Anfrage in seiner Beschreibung mitgeschickt
und kostet damit ein paar Tokens pro Anfrage – Abschalten lohnt sich, wenn eine Fähigkeit auf dieser
Installation ohnehin nichts zu tun hätte (zum Beispiel die Mailsuche, wenn das interne Mailsystem
nicht genutzt wird) oder wenn eine Installation bewusst nichts an den KI-Anbieter übertragen will,
was über das interne Mailsystem läuft – das Postfach-Tool ist der Kandidat dafür, weil sein
Suchergebnis (Absender, Betreff, ein Auszug von höchstens 600 Zeichen je Nachricht) als Text an den
Anbieter geht.

Für das Tool „Seiten und Administrationsseiten finden" gilt eine Besonderheit: Es findet nur, was
ILIAS selbst mit den vom Nutzer verwendeten Begriffen beschreibt. Sucht jemand mit einem
hausinternen Namen, den ILIAS nicht kennt (etwa „Benutzerverwaltung" für die Seite *ILIAS-Konten*),
lässt sich das unter *Administration » Sprachen* bei der Plugin-Variable
`builtin_tool_pages_alias_<Seitentyp>` nachtragen – anschließend *Sprachen neu laden* ausführen.
Das ist der vorgesehene Weg, kein Workaround.

#### Reiter „Bildgenerierung"

Andere Plugins können über AiConnect **Bilder aus einer Textbeschreibung** erzeugen lassen, zum
Beispiel ein Titelbild für einen Kurs. Wo es dafür eine Schaltfläche gibt, entscheidet das jeweilige
Plugin. Ob sie funktioniert, wer sie nutzen darf und wie viele Bilder möglich sind, wird hier
festgelegt.

Die Funktion ist **optional**. Bietet die eingerichtete Plattform keine Bildmodelle an, zeigt der
Reiter nur einen Hinweis, und alle anderen Funktionen von AiConnect bleiben unberührt.

| Feld | Bedeutung |
|---|---|
| **Bildgenerierung aktivieren** | Ohne Häkchen kann niemand Bilder erzeugen. **Voreinstellung: aus.** Eine Aktualisierung von AiConnect schaltet die Funktion nicht ein. |
| **Bildmodell** | Das Modell, mit dem alle Plugins Bilder erzeugen. AiConnect kennt *FLUX.1-schnell* (ein Bild pro Anfrage, drei feste Größen) und *FLUX.2-klein-4B* (bis zu zehn Bilder pro Anfrage, freie Größen in 16er-Schritten, JPEG oder PNG); angeboten wird davon, was auch im Modellkatalog der Plattform steht. |
| **Erlaubte Rollen** | Nur Personen mit einer dieser globalen Rollen können Bilder erzeugen. **Voreinstellung: nur Administrator.** Keine Auswahl bedeutet: niemand. Das ist anders als bei den MCP-Servern, wo keine Auswahl „alle" bedeutet. Der anonyme Zugang ist immer ausgeschlossen, auch wenn seine Rolle ausgewählt ist. |
| **Bilder pro Benutzer und Monat** | Wie viele Bilder eine Person im Kalendermonat erzeugen darf. Voreinstellung: 20. Eine Anfrage, die mehr Bilder verlangt, als noch übrig sind, wird ganz abgelehnt, bevor etwas an den Anbieter geht. |
| **Gesamtlimit für alle Benutzer pro Monat** | Optional. Eine Obergrenze für die ganze Installation im Kalendermonat, zusätzlich zum Limit pro Person. Damit ist die Rechnung für Bilder nach oben begrenzt. |

Drei Punkte, die man wissen sollte:

- **Abgerechnet wird pro Bild, nicht nach Tokens.** Deshalb zählt AiConnect Bilder in Bildern. Das
  Token-Budget der Personen bleibt davon unberührt.
- **Jedes Bild ist als KI-erzeugt gekennzeichnet.** AiConnect schreibt eine maschinenlesbare
  Kennzeichnung (IPTC-Metadaten „trainedAlgorithmicMedia") in jede PNG- und JPEG-Datei, und das
  nutzende Plugin bekommt einen Hinweistext wie *„Mit KI erzeugt (FLUX.1-schnell)"* für die sichtbare
  Kennzeichnung mit. Ob es ihn anzeigt, liegt beim Plugin.
- **AiConnect speichert keine Bilder und keine Beschreibungen.** Gezählt wird nur, wer wann wie
  viele Bilder mit welchem Modell erzeugt hat.

#### Reiter „MCP"

Hier werden externe **MCP-Server** eingetragen – Dienste außerhalb von ILIAS, die der KI eigene
Werkzeuge anbieten. Es können beliebig viele eingetragen werden; ihre Werkzeuge stehen danach
**automatisch allen** auf AiConnect aufsetzenden Plugins zur Verfügung, ohne dass dort etwas
eingerichtet werden müsste.

Beim Anlegen oder Bearbeiten eines Servers:

| Feld | Bedeutung |
|---|---|
| **Bezeichnung** | Nur für diese Übersicht – die KI sieht sie nicht. |
| **Namenspräfix** | Steht vor jedem Tool-Namen dieses Servers, damit zwei Server mit gleichnamigen Tools sich nicht in die Quere kommen. Leer lassen genügt, dann wird es aus der Bezeichnung gebildet. |
| **Endpunkt** | Die HTTP-Adresse des Servers, beginnend mit `http://` oder `https://`. Nur HTTP wird unterstützt. |
| **Zugangstoken** | Wird als `Authorization: Bearer …` mitgeschickt; leer lassen, wenn keine Anmeldung nötig ist. |
| **Aktiv** | Nur die Tools aktiver Server werden der KI angeboten. Ein inaktiver Server behält Zugangsdaten und Katalog. |
| **Zusätzlicher Hinweis für die KI** | Wird jeder Tool-Beschreibung dieses Servers vorangestellt – hier gehört hin, *wann* ein ILIAS-Nutzer an dieses Werkzeug verwiesen werden soll, weil die Server-eigenen Beschreibungen nur sagen, *was* ein Tool tut. |
| **Zugelassene Rollen** | Wer keine dieser Rollen hat, bekommt die Tools dieses Servers gar nicht erst angeboten – das Modell erfährt nicht einmal, dass sie existieren. Keine Auswahl bedeutet: alle dürfen. **Dies ist die einzige Zugriffsschranke, die ein MCP-Server hat** – anders als beim Vektorindex prüft hier niemand die ILIAS-Rechte pro Treffer nach; was der Server antwortet, bekommt die fragende Person ungeprüft. |

Zwei Punkte, die sonst überraschen:

- **Der Tool-Katalog eines Servers wird nicht automatisch aktualisiert.** Nach dem Anlegen wird er
  einmal abgeholt; ein neues Tool auf dem Server bleibt unsichtbar, bis über *Katalog
  aktualisieren* (oder *Alle Kataloge aktualisieren*) erneut gefragt wird. Das ist Absicht – sonst
  müsste jede Chat-Anfrage erst beim Server nachfragen.
- **Ein aktiver Server ohne Katalog liefert gar nichts, ohne jede Fehlermeldung.** Die Liste weist
  auf diesen Zustand ausdrücklich hin und ist damit die wichtigste Stelle, an der ein
  MCP-Server-Problem überhaupt auffällt.

Ein zusätzliches, für alle Server gemeinsames Feld:

- **Zeitüberschreitung (Sekunden)** – wie lange eine Chat-Anfrage im schlechtesten Fall durch einen
  Tool-Aufruf länger dauern darf. Voreinstellung: 15 Sekunden.

Über *Tools anzeigen* lässt sich für jeden Server einsehen, was das Sprachmodell tatsächlich
bekommt: der Name auf dem Server, der Name, den die KI nutzt, die Beschreibung und das
JSON-Schema der Argumente.

#### Reiter „Token Verbrauch"

Zeigt den Verbrauch aller Personen im Detail (pro Nutzer, Modell, aufrufendem Plugin und Tag) sowie
darüber eine Reihe abgeleiteter Kennzahlen: der laufende Monat im Vergleich zum Vormonat, wie viele
Personen an ihrem Monats- beziehungsweise Wochenlimit angekommen sind, ein Zwölf-Monats-Verlauf,
die Verteilung des Verbrauchs auf Plugins und auf Modelle, sowie Signale aus dem
Anfrage-Protokoll (etwa wie viele Anfragen Tool-Aufrufe ausgelöst haben). Alle diese Kennzahlen
werden aus derselben Tabelle berechnet, die darunter zu sehen ist – es gibt keine zweite
Datenquelle, die aus dem Takt geraten könnte.

Sobald die Bildgenerierung eingeschaltet ist oder im laufenden Monat Bilder erzeugt wurden, gibt es
einen eigenen Bereich **Bilder**: wie viele Bilder im Vergleich zum Vormonat, von wie vielen
Personen, wie viele davon an ihrem Bilderlimit sind und, falls eingerichtet, das Gesamtlimit als
Balken. In beiden Tabellen erscheint eine Spalte **Bilder**. Die Token-Zahlen bleiben davon
unberührt.

Die Aktion **Verbrauchstabelle leeren** liegt ebenfalls hier, mit Rückfrage: Sie löscht alle bisher
aufgezeichneten Verbrauchsdaten unwiderruflich; das monatliche Budget-Tracking beginnt danach für
alle wieder bei 0.

### Der Harvester und die Cron-Jobs

Zwei Cron-Jobs sorgen dafür, dass Inhalte in den Index gelangen, unter *Administration »
Hintergrundaufgaben*:

- **AiConnect - DataHarvester.** Der reguläre, vollständige Lauf. Er geht jedes Objekt jedes
  eingeschalteten Typs durch, vergleicht einen kompakten Prüfwert mit dem letzten Lauf und liest nur
  neu ein, was sich wirklich geändert hat. Er ist die **Autorität**: Er findet jede Änderung von
  selbst, auch ohne Zutun der ILIAS-Oberfläche, und räumt am Ende jedes Laufs verwaiste Einträge auf
  – Objekte, die gelöscht, endgültig entfernt oder deren Typ nicht mehr indiziert wird.
- **AiConnect - DataHarvester (event queue).** Ein zweiter, häufiger laufender Job, der auf eine
  Warteschlange reagiert: Sobald ein Objekt in ILIAS angelegt, geändert, verschoben oder
  wiederhergestellt wird, landet es dort, und dieser Job liest es innerhalb weniger Minuten statt
  erst beim nächsten vollen Lauf ein. Ein **gelöschtes** Objekt verschwindet sofort aus der Suche,
  noch innerhalb derselben Anfrage, die es gelöscht hat – dafür ist kein Cron-Lauf nötig.

Wichtig für den Betrieb: **Der Event-Job macht den vollen Lauf nicht überflüssig.** Nicht jede
Änderung in ILIAS löst ein Ereignis aus – bearbeitete Wiki-Seiten, Lernmodul-Seiten, Dateien, Blogs
und Inhaltsseiten tun das zum Beispiel nicht. Auch ein **neu angelegter Ordner** meldet sich nicht:
ILIAS löst für ihn kein Ereignis aus, sodass er erst beim nächsten vollen Lauf in die Suche kommt
(wird er umbenannt oder gelöscht, greift der Event-Weg wieder). Ohne den regulären Lauf würde eine
bearbeitete Wiki-Seite nie neu eingelesen. Beide Jobs sollten also aktiv sein; der Event-Job macht
Änderungen nur *schneller* sichtbar, nicht *vollständiger*.

Nach einer Änderung an `plugin.xml` – etwa nach einem Plugin-Update, das den Ereignis-Mechanismus
betrifft – muss das ILIAS-Setup einmal aktualisiert werden (`composer dump-autoload` im
ILIAS-Wurzelverzeichnis erledigt das); ein bloßes erneutes Aktivieren des Plugins reicht dafür
nicht.

### Was landet im Index?

Die vollständige, nach Objekttyp gegliederte Übersicht steht in
[docs/INDIZIERTE-DATEN.md](INDIZIERTE-DATEN.md) (auf Deutsch, für Administration und Datenschutz
geschrieben). Drei Regeln gelten dabei durchgängig:

1. **Nichts wird indiziert, was eine Person nicht auch in der Oberfläche sehen dürfte.**
   Deaktivierte Seiten, Beiträge in Moderation, zensierte Beiträge, unveröffentlichte Entwürfe und
   Datensätze aus geschützten Tabellen bleiben draußen.
2. **Die Rechteprüfung entscheidet bei jeder Anfrage neu**, nicht nur beim Einlesen. Der Index
   enthält zwar eine Rollenliste als schneller Vorfilter, maßgeblich ist aber
   `ilAccess::checkAccess('read', …)` pro Treffer und pro Person, bei jeder Anfrage.
3. **Personennamen werden nicht indiziert** – keine Autorinnen und Autoren von Forenbeiträgen oder
   Blogeinträgen, keine Kontaktdaten von Sitzungsleitungen, keine Abgaben, keine Stimmen, keine
   Umfrageantworten.

Auf einen Blick, was ganz **ohne** Schalter draußen bleibt: der Inhalt von Tests und Fragenpools
(die Fragen kämen mit ihren richtigen Antworten – das wäre in einem Index, dessen Zweck es ist,
Fragen zu beantworten, der Lösungsschlüssel) und Chatraum-Verläufe. Alles andere lässt sich über
*Indizierte Objekttypen* im Reiter *Suche und Index* an- und abschalten.

Ein **offline** geschaltetes Objekt bleibt im Index – Absicht, denn `ilAccess` verweigert es
zentral allen ohne Schreibrecht, sodass Autorinnen und Autoren es finden und sonst niemand. Ein
Objekt im **Papierkorb** verliert seine Einträge beim nächsten Lauf und bekommt sie beim
Wiederherstellen zurück; ein **endgültig gelöschtes** Objekt wird vom Aufräumlauf entfernt.

### Datenschutz und Rechte – die Administrations-Perspektive

- Die vier personenbezogenen eingebauten Fähigkeiten (Lernfortschritt, Kalender, Mail, Fristen)
  **speichern nichts**. Sie lesen im Moment der Frage und verwenden das Ergebnis für genau diese
  eine Antwort – weder im Vektorspeicher noch in einer Tabelle dieses Plugins bleibt davon etwas
  zurück.
- Ruft das Sprachmodell ein Werkzeug auf, geht dessen Antwort als **Text an den KI-Anbieter**. Beim
  Postfach-Tool betrifft das Absender, Betreff und einen Auszug des Nachrichtentextes (höchstens
  600 Zeichen je Nachricht). Läuft über das interne Mailsystem einer Installation Vertrauliches, ist
  das der Punkt, an dem eine bewusste Entscheidung fällig ist – siehe die Beschreibung des
  Postfach-Tools im Reiter *Tools*.
- **Kein Werkzeug – weder ein eingebautes noch ein MCP-Werkzeug – nimmt eine Nutzer-ID als
  Parameter.** Die fragende Person kommt immer aus der Sitzung, nie aus einer Eingabe. Das ist
  bewusst so gebaut, damit kein Chatbot versehentlich zu einer Auskunftsstelle über andere Personen
  werden kann.
- MCP-Server haben, anders als der Vektorindex, **kein eigenes ILIAS-Rechtemodell**. Die
  *Zugelassenen Rollen* je Server sind die einzige Schranke; wer sie hat, bekommt die volle Antwort
  des Servers ungeprüft.

### Wartung und Fehlerbehebung

| Symptom | Erster Blick |
|---|---|
| Ein Objekt wird gar nicht gefunden | Läuft der Cron-Job? Ist der Objekttyp unter *Indizierte Objekttypen* angehakt? Bei einem Plugin-Objekt zusätzlich: ist das Plugin aktiv? |
| Eine Änderung braucht immer noch eine Stunde | Läuft der Cron-Job *AiConnect - DataHarvester (event queue)*? Wurde nach dem letzten Plugin-Update das ILIAS-Setup aktualisiert? |
| Ein gelöschtes Objekt ist noch auffindbar | Der nächste volle Lauf räumt es in jedem Fall weg; bis dahin zeigt `tests/Manual/index_queue.php show` den Zustand der Warteschlange. |
| Etwas erscheint, das nicht erscheinen darf | Sofort melden, mit Objekttyp und Referenz-ID – das ist die Fehlerkategorie, die wehtut. |
| Im Profil fehlt der Tab „KI-Nutzung" | Ist das Plugin aktiv, und steht `AICONNECT_PLATFORM_API_KEY` in der [Schlüsseldatei](#die-schlüsseldatei)? Ohne Key meldet sich das Plugin als inaktiv. Der Reiter *Plattform und Modell* sagt, was mit der Datei ist. |
| Der Harvester indiziert nichts, in der Oberfläche sieht alles richtig aus | Vermutlich darf der Cron-Benutzer die Schlüsseldatei nicht lesen. `sudo -u <Cron-Benutzer> php .../tests/Manual/secrets.php` ausführen. |
| Nach dem Update ist das Plugin plötzlich inaktiv | Die Schlüssel wurden nicht automatisch übernommen, siehe [Umstieg von einer älteren Version](#umstieg-von-einer-älteren-version). |
| Im Profil steht ein roher Schlüssel statt eines Textes | *Administration » Plugins » AiConnect » Aktionen » Sprachen neu laden* ausführen. |
| Der Chatbot antwortet plötzlich gar nicht mehr | Budget aufgebraucht? Der Tab *KI-Nutzung* der betroffenen Person sagt, ob es die Woche oder der Monat war. |
| Der Chatbot kennt das heutige Datum nicht | Ist „Datum und Uhrzeit" im Reiter *Tools* angehakt, und nennt der System Prompt dieses Werkzeug ausdrücklich? |
| Ein MCP-Server liefert nichts, ohne Fehlermeldung | Im Reiter *MCP* nachsehen: Ein aktiver Server ohne Tool-Katalog liefert nichts – *Katalog aktualisieren* ausführen. |
| Der Chatbot nennt bei „Wo finde ich …?" die falsche oder keine Seite | Vermutlich fehlt der verwendete Begriff in ILIAS' eigenen Beschreibungen. Unter *Administration » Sprachen* die Plugin-Variable `builtin_tool_pages_alias_<Typ>` ergänzen, danach *Sprachen neu laden*. |

---

## Weiterführende Dokumente

| Dokument | Inhalt |
|---|---|
| [README.md](../README.md) | Installation, Qdrant-Betrieb, die beiden Prompt-Felder im Detail |
| [docs/API_DOCUMENTATION.md](API_DOCUMENTATION.md) | Wie andere Plugins AiConnect ansprechen |
| [docs/INDIZIERTE-DATEN.md](INDIZIERTE-DATEN.md) | Die vollständige Aufschlüsselung, was jeder Objekttyp in den Index gibt |
