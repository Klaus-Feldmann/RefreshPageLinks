# RefreshPageLinks 0.1.0

Eine eigenständige MediaWiki-Erweiterung zur gezielten Aktualisierung der abgeleiteten Seitendaten einer bestehenden Seite. Entstanden aus der Arbeit mit UserAI und dem Werkzeug `refresh-page-links` in AufEinWort.

[English](README.md) · [Versionshinweise](RELEASE-NOTES.md)

## Voraussetzungen
- MediaWiki 1.47.0 oder neuer (lokal mit 1.47.0 erprobt)
- Keine weiteren Extensions notwendig; keine eigenen Datenbanktabellen.
- Lizenz: GPL-2.0-or-later.

## Installation
1. Den Ordner `RefreshPageLinks` in `extensions/` ablegen.
2. In LocalSettings.php ergänzen:

```php
wfLoadExtension( 'RefreshPageLinks' );
```

Kein Datenbankschema-Update erforderlich. Standardmäßig ist das Benutzerrecht `refreshpagelinks` der Gruppe `sysop` zugewiesen. Weitere berechtigte Gruppen können ausdrücklich hinzugefügt werden:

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
- PHP-Syntax und JavaScript-Syntax.
- Lokaler Integrationstest in einer isolierten MediaWiki-1.47.0-/MariaDB-Testdatenbank mit absichtlich veralteten Kategoriezuordnungen, Vorlagenänderung bei angehaltenen Jobs, unterschiedlichen Namensräumen, Berechtigungsprüfungen einschließlich eines angemeldeten Benutzers ohne RPL-Recht und Abweisung eines ungültigen CSRF-Tokens.
- Prüfskript `tests/local-integration.php` darf nur in der dafür vorgesehenen Wegwerf-Testdatenbank ausgeführt werden.
- Praktischer Test des installierten Dialogs in AufEinWort (Seite Kupfer): 19 → 17 Kategoriezugehörigkeiten; zwei veraltete Wikidata-Wartungskategorien wurden entfernt, der native Abschluss wurde bestätigt und die Seitenrevision blieb unverändert.
- Geprüft mit MediaWiki 1.47.0 und MariaDB; andere MediaWiki-Versionen, Datenbankplattformen und Skins sind nicht gesondert qualifiziert.

Softwaredesign: Klaus Feldmann / AufEinWort. Programmierung: ChatGPT/Sophos.

[GitHub](https://github.com/Klaus-Feldmann/RefreshPageLinks) · [GPL-2.0-or-later](COPYING)
