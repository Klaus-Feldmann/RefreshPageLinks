# RefreshPageLinks 0.5.0

Eine eigenständige MediaWiki-Erweiterung zur gezielten Aktualisierung der abgeleiteten Seitendaten einer bestehenden Seite. Entstanden aus der Arbeit mit UserAI und dem Werkzeug `refresh-page-links` in AufEinWort.

[English](README.md) · [Versionshinweise](RELEASE-NOTES.md)

## Zusammenspiel mit UserAI (0.4.0)

UserAI ab 0.6.3 (einschließlich 0.6.6) kann über den serverseitigen Auswahlplan die aktuelle Seite, alle gleichnamensräumigen Unterseiten, unmittelbare Kategoriemitglieder oder unmittelbare Einordnungseinträge auswählen. Ein Auftrag umfaßt bis zu 5.000 Seiten einschließlich der Oberseite. Bei Überschreitung ist eine ausdrückliche Entscheidung erforderlich; ein genehmigter Teilauftrag erfaßt 5.000 zugehörige Seiten ohne Oberseite. Jede konkrete Seiten-/Revisions-ID wird freigegeben und durch RPL aktualisiert; bei vollständiger Auswahl erfolgt die Oberseite nur nach Bestätigung sämtlicher zugehöriger Seiten. Im Browser stehen 100, 250, 500 oder 1.000 Seiten zur Auswahl (Vorgabe 1.000); die UAI-Wartungsgrenze und das CLI-Skript bleiben unverändert. Der angemeldete Benutzer benötigt das RPL-Recht und die nativen Rechte.

## Voraussetzungen
- MediaWiki 1.47.0 oder neuer (lokal mit 1.47.0 erprobt)
- Keine weiteren Extensions notwendig. Seit 0.5.0 speichern zwei RPL-Datenbanktabellen die bestätigte Seitenauswahl und Ergebnisse.
- Lizenz: GPL-2.0-or-later.

## Installation
1. Den Ordner `RefreshPageLinks` in `extensions/` ablegen.
2. In LocalSettings.php ergänzen:

```php
wfLoadExtension( 'RefreshPageLinks' );
```

Bei Installation oder Update auf 0.5.0 erforderlich:

```bash
php maintenance/run.php update --quick
php maintenance/run.php rebuildLocalisationCache --force
```

Dauerhaft laufende Job-Prozesse nach dem Austausch der Dateien neu starten. Kein UAI- oder MCP-Update erforderlich. Standardmäßig ist das Benutzerrecht `refreshpagelinks` der Gruppe `sysop` zugewiesen. Weitere berechtigte Gruppen können ausdrücklich hinzugefügt werden:

```php
$wgGroupPermissions['meine-gruppe']['refreshpagelinks'] = true;
```

Die nativen Rechte `purge` und `linkpurge` sowie Leserechte bleiben Voraussetzung. Schreibschutz und Sperren werden beachtet. Anonyme Benutzer können die Funktion nicht ausführen.

## Anwendung
In Vector 2022 erscheint unter den Seitenwerkzeugen (Allgemein) der neue Eintrag **Seitenverknüpfungen aktualisieren**. Ein Klick aktualisiert gezielt die aktuelle Seitenrevision und öffnet anschließend einen schließbaren Ergebnisdialog. Bei deaktiviertem JavaScript steht eine normale Bestätigungsseite mit Ergebnisbericht zur Verfügung.

Die Beschriftung des Werkzeugeintrags lässt sich über die Systemnachricht **MediaWiki:Refreshpagelinks-toolbox** ändern (ggf. sprachspezifisch über **MediaWiki:Refreshpagelinks-toolbox/de**). Der Dialogtitel ist separat über **MediaWiki:Refreshpagelinks** änderbar. Deutsch und Englisch sind enthalten.

Das Werkzeug wird nicht auf Spezialseiten, nicht vorhandenen Seiten, Versionsvergleichen und ausdrücklich aufgerufenen älteren Revisionen angeboten.

## Abgrenzung zu Cache-Leerung und Nullbearbeitung

| Verfahren | Was geschieht? | Abgeleitete Verknüpfungsdaten |
| --- | --- | --- |
| Cache leeren | Macht den Seitencache ungültig, ohne eine Bearbeitung auszuführen. | Eine erzwungene Aktualisierung der Verknüpfungstabellen ist nicht Teil einer einfachen Cache-Leerung. |
| Nullbearbeitung | Durchläuft den normalen Speichervorgang bei unverändertem Inhalt; keine neue Revision. | MediaWiki kann auch hier einen LinksUpdate ausführen. Die Aktualisierung ist Teil der normalen Nachbearbeitung; sie hat nicht die ausdrückliche Aktualitätsvorgabe des erzwungenen Link-Updates. |
| RefreshPageLinks | Invalidiert den Cache, aktualisiert den Parser-Cache und fordert gezielt die Aktualisierung der Verknüpfungsdaten mit einer Aktualitätsvorgabe an; kein Bearbeitungsvorgang. | Beobachtet das passende native Abschlussereignis, prüft die Seitenrevision und berichtet geänderte Kategoriezugehörigkeiten. |

RPL verwendet keinen eigenen Kategoriealgorithmus. Es ist eine gezielte, überprüfbare Ausführung der nativen MediaWiki-Funktion, vergleichbar mit `action=purge&forcelinkupdate=1`. Auch Nullbearbeitungen können veraltete Kategorieeinträge beseitigen. Unterschiedliche Ergebnisse sind ein diagnostischer Hinweis, kein Beweis für eine bestimmte Fehlerursache. Ein noch bestehender TemplateStyles- oder Lua-Fehler wird durch RPL nicht im Quelltext korrigiert.

## Zugehörige Seiten im Seitenwerkzeug

Der Auswahldialog bietet **Nur aktuelle Seite** und je nach Seitentyp:

- **Alle Unterseiten, danach die aktuelle Seite**: in Namensräumen mit aktivierten Unterseiten werden sämtliche vorhandenen Unterseiten im selben Namensraum ausgewählt; tiefere Unterseiten werden vor ihren Oberseiten angefordert.
- **Unmittelbare Mitglieder, danach die Kategorieseite**: alle direkten Mitglieder einschließlich Dateien und Unterkategorien, jedoch nicht die Mitglieder dieser Unterkategorien.
- **Unmittelbare Einträge, danach die Einordnungsseite**: bei installiertem Class 0.3.0 über dessen konfigurierten Namensraum und berechtigungsgeprüfte Mitgliederabfrage. Class ist optional.

Wähle **100, 250, 500 oder 1.000** Seiten je Durchlauf (Vorgabe 1.000). Der Plan wird zunächst nur gelesen; er enthält Seitentitel, Seiten- und Revisions-IDs und wird konkret geprüft und bestätigt. Überschreitet die Auswahl die gewählte Grenze einschließlich der Oberseite, werden nach ausdrücklicher Zustimmung zur Teilauswahl exakt so viele zugehörige Seiten ohne Oberseite zur Bestätigung vorgelegt. Der Server prüft die bestätigte Vorschau nochmals vor der Speicherung.

RPL 0.5.0 führt die gleiche Einzelaktualisierung in serverseitigen Paketen von höchstens 100 Seiten aus. Nach acht Sekunden wird innerhalb eines Pakets keine weitere Seite begonnen; eine einzelne langsame Aktualisierung kann das Zeitbudget überschreiten. Jede beanspruchte Seite und jedes Ergebnis wird dauerhaft gespeichert. Die nativen Rechte, CSRF-, Revisions- und Ratenlimitprüfungen bleiben wirksam. Die gewählte Seitenzahl ist keine zeitbezogene Rate oder globale Begrenzung gleichzeitig arbeitender Benutzer.

Nach dem laufenden Paket kannst du anhalten. Wenn du RPL auf derselben Oberseite mit demselben Benutzerkonto erneut öffnest, kannst du den gespeicherten Zustand prüfen, einen bereitstehenden oder angehaltenen Durchlauf fortsetzen, Einzelergebnisse in Gruppen von bis zu 50 ansehen oder den Durchlauf endgültig beenden. Das Schließen der Seite startet kein neues Paket. Bei einem Verbindungsabbruch liest RPL den gespeicherten Stand und wiederholt keinen ungewissen Vorgang automatisch. Ein laufendes Paket gilt nach 15 Minuten als veraltet; nur wenn gerade kein Einzelvorgang beansprucht war, darf es erneut fortgesetzt werden. Andernfalls muß der ungewisse Vorgang vor einer ausdrücklichen Beendigung geprüft werden. Beenden macht eine bereits ausgelöste Aktualisierung nicht rückgängig.

Die aktuelle Seite wird zuletzt und nur dann angefordert, wenn sämtliche zuvor angeforderten Aktualisierungen bestätigt sind. Bei ausstehenden Vorgängen werden andere zugehörige Seiten weiterhin verarbeitet, aber die Aktualisierung der Oberseite wird zurückgestellt. Bei geänderten, fehlgeschlagenen oder nicht überprüfbaren Anfragen wird der Durchlauf angehalten. Die Ergebnisse bleiben bis zur ausdrücklich bestätigten neuen Auswahl desselben Benutzers auf derselben Oberseite gespeichert. Keine automatische Fortsetzung über die bestätigte Auswahl hinaus; bei einer neuen Auswahl können verbliebene Mitglieder erneut ausgewählt werden. Ohne JavaScript bleibt das bisherige Einzel-Seitenformular nutzbar.

Die lesende API `action=refreshpagelinksplan` erwartet Seitentitel, pageid, revid, Umfang, Limit und gegebenenfalls die ausdrückliche Teilauswahl. Sie liefert einen Prüfwert für die konkrete Vorschau. Die durch CSRF geschützte POST-API `action=refreshpagelinksbatch` speichert anhand dieses Prüfwerts die Auswahl und steuert Status, Paketausführung, Anhalten, Fortsetzen, Beenden und Ergebnislisten. Die bisherige Einzel-API `refreshpagelinks` für UAI bleibt unverändert.

## Wartungsskript / Stapelverarbeitung

Im MediaWiki-Installationsverzeichnis:

```bash
php maintenance/run.php RefreshPageLinks:refreshPageLinks --namespace 14 --dry-run --verbose
php maintenance/run.php RefreshPageLinks:refreshPageLinks --namespace 14 --verbose
```

Der erste Aufruf ermittelt lediglich die Kategorieseiten. Der zweite führt für jede ausgewählte Seite denselben RPL-Aktualisierungsvorgang wie das Seitenwerkzeug aus. Kein Seiteninhalt wird bearbeitet und keine Revision erzeugt. Jeder konfigurierte Namensraum mit nichtnegativer Nummer ist auswählbar, z. B. 0 (Hauptnamensraum), 10 (Vorlage) und 828 (Modul). Bei Namensraum 14 werden die Zuordnungen **der Kategorieseiten selbst** aktualisiert, nicht automatisch sämtliche Mitglieder dieser Kategorien.

Mitgliedsseiten einer bestimmten Kategorie können alternativ (und in Verbindung mit der Namensraumauswahl) verarbeitet werden:

```bash
php maintenance/run.php RefreshPageLinks:refreshPageLinks --category "Beispiel" --recursive --namespace 14 --dry-run --verbose
```

| Parameter | Funktion |
| --- | --- |
| `--namespace ID` | Seiten des angegebenen Namensraums auswählen. |
| `--category NAME` | Unmittelbare Mitgliedsseiten einer Kategorie auswählen. |
| `--recursive` | Auch Mitglieder untergeordneter Kategorien auswählen; Zyklen und Mehrfachzuordnungen werden berücksichtigt. |
| `--start ID` | Ab dieser Seiten-ID einschließlich beginnen (Standard 1). |
| `--limit N` | Höchstens N unterschiedliche Seiten in aufsteigender ID-Reihenfolge auswählen. |
| `--dry-run` | Keine Aktualisierung; Auswahl zählen, mit verbose auch auflisten. |
| `--verbose` | Jede Seite, Ergebnis und beobachtete Kategorieänderungen ausgeben. |

Die Auswahl erfolgt vor der Aktualisierung aus den gespeicherten Kategoriezuordnungen (einschließlich veralteter Einträge), mit Seiten- und Revisions-ID. Mindestens eine Auswahlbedingung ist erforderlich, um versehentliche Komplettdurchläufe zu vermeiden. Die rekursive Auswahl betrifft nur die Kategorienhierarchie, nicht die Link-Aktualisierung der einzelnen Seite. Die Momentaufnahme benötigt Speicher entsprechend der Größe der Auswahl; bei großen Beständen empfiehlt sich zuerst ein Testlauf.

Das Wartungsskript setzt administrativen Serverzugang voraus, nicht die Anmeldung eines Wiki-Benutzers. Es ist nicht über einen Web-Endpunkt verfügbar. Schreibschutz, Seiten-/Revisionsidentität und unterdrückter Revisionstext werden geprüft. Die bisherigen Rechte-, CSRF- und Ratenbegrenzungsprüfungen der Webaktion und API bleiben unverändert. Der Abschlussbericht unterscheidet bestätigte, ausstehende, geänderte, übersprungene und fehlgeschlagene Vorgänge, beobachtete Kategorieänderungen und die nächste Seiten-ID. Bei nicht bestätigten Vorgängen endet das Skript mit einem von null verschiedenen Exitcode. Vor einer Wiederholung sind diese Fälle zu prüfen; keine automatische Wiederholung.

## Verarbeitung
- Identität und aktuelle Revisions-ID prüfen.
- Native Funktionen von MediaWiki: WikiPage::doPurge(), updateParserCache() und doSecondaryDataUpdates() mit recursive=false, PRESEND und freshness=Zeitpunkt der Anforderung.
- Nur die ausgewählte Seite wird direkt aktualisiert, keine rekursive Aktualisierung abhängiger Seiten.
- Ausstehende native DeferredUpdates des Requests ausführen.
- Das passende, nichtrekursive LinksUpdateComplete-Ereignis beobachten und die Seitenidentität/-revision nochmals prüfen.
- Vorher/Nachher-Kategoriezugehörigkeiten aus der Primärdatenbank vergleichen.
- Den Updateabschluss nur als bestätigt melden, wenn das passende native Ereignis beobachtet wurde. Andernfalls kann eine Jobausführung noch ausstehen. Keine automatische Wiederholung.
- Kein Seiteninhalt wird geschrieben, keine Revision erzeugt. Erweiterungsspezifische weitere Jobs können unabhängig davon anfallen; deren Abschluss wird nicht behauptet.

Der Bericht ist auf 100 hinzugekommene und 100 weggefallene Kategorienamen begrenzt. Die Gesamtzahlen bleiben bei bis zu 5000 Kategorien pro Momentaufnahme erhalten. Darüber wird ausdrücklich gemeldet, dass die Momentaufnahme zu groß ist. Die native Verarbeitung selbst wird hierdurch nicht begrenzt. Der Bericht ist eine Momentaufnahme, keine Transaktionsgarantie gegenüber gleichzeitigen Bearbeitungen.

Die API `action=refreshpagelinks` akzeptiert ausschließlich POST mit CSRF-Token, Seitentitel, erwarteter pageid und revid. Sie ist nicht von UserAI abhängig.

## Prüfung

- API-Integrationstests mit MediaWiki 1.47.0 / MariaDB mit und ohne Class 0.3.0: genaue Unterseitenauswahl, tiefste Unterseiten zuerst, direkte Kategorie- und Einordnungseinträge, Oberseite zuletzt, Reparatur veralteter Zuordnungen, Revisionsidentität, Berechtigungsprüfung und lesende Planung. Test: `tests/web-batch-integration.php` ausschließlich in der Wegwerf-Testdatenbank. Der JavaScript-Controllertest prüft Bestätigung, Paketverarbeitung, Unterbrechung, Wiederaufnahme nach Antwortverlust und Mehrfachaufrufschutz. Der optionale Test RPL_LARGE_FIXTURE=1 bestätigte 1.000 reale Aktualisierungen in zehn Paketen einschließlich Anhalten, Fortsetzen und vollständiger Ergebnisliste. Die interaktive Browseroberfläche ist noch in einer Installation zu erproben.

- Stapel-Integrationstest mit MediaWiki 1.47.0 und MariaDB: Testlauf ohne Änderungen, Namensraum-/Kategorieauswahl, rekursive Zyklen und Mehrfachzuordnungen, Start-ID und Begrenzung, Behebung veralteter Kategoriezuordnungen bei unveränderter Revision und unveränderten Seiten außerhalb der Auswahl. Ungültige und unbeschränkte Auswahl wird abgewiesen. Nur für die ausdrücklich freigegebene Wegwerf-Testdatenbank: `RPL_DISPOSABLE_FIXTURE=1 bash tests/batch-integration.sh /path/to/mediawiki /path/to/LocalSettings.php`.
- PHP-Syntax und JavaScript-Syntax.
- Lokaler Integrationstest in einer isolierten MediaWiki-1.47.0-/MariaDB-Testdatenbank mit absichtlich veralteten Kategoriezuordnungen, Vorlagenänderung bei angehaltenen Jobs, unterschiedlichen Namensräumen, Berechtigungsprüfungen einschließlich eines angemeldeten Benutzers ohne RPL-Recht und Abweisung eines ungültigen CSRF-Tokens.
- Prüfskript `tests/local-integration.php` darf nur in der dafür vorgesehenen Wegwerf-Testdatenbank ausgeführt werden.
- Praktischer Test des installierten Dialogs in AufEinWort (Seite Kupfer): 19 → 17 Kategoriezugehörigkeiten; zwei veraltete Wikidata-Wartungskategorien wurden entfernt, der native Abschluss wurde bestätigt und die Seitenrevision blieb unverändert.
- Geprüft mit MediaWiki 1.47.0 und MariaDB; andere MediaWiki-Versionen, Datenbankplattformen und Skins sind nicht gesondert qualifiziert.

Softwaredesign: Klaus Feldmann / AufEinWort. Programmierung: ChatGPT/Sophos.

[GitHub](https://github.com/Klaus-Feldmann/RefreshPageLinks) · [GPL-2.0-or-later](COPYING)

Die produktive Bedienung von RPL 0.5.0 auf AufEinWort wurde durch den Betreiber mit gespeicherter Stapelverarbeitung, mehrfacher Fortsetzung und tatsächlichem Austragen veralteter Kategorieeinträge erprobt. Eine unterbrechungsfreie Browser-Stapelverarbeitung wird nicht behauptet.
