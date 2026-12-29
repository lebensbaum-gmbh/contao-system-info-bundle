# Isoliertes Agentenupdate in der internen Beta

Unter „Wartung und Pakete prüfen“ erscheint nach erfolgreicher Prüfung bei unterstützten Agenten die separate Agentenprüfung. Ziel ist ausschließlich `dev-feature/maintenance-repair-ui-20261215` aus dem GitHub-Repository von Lebensbaum. Die Zentrale darf weder einen Paketnamen noch eine Quelle vorgeben. Vor der Installation den angezeigten Commit mit dem getesteten Stand abgleichen. Diese Funktion ist für die beiden Beta-Zweige vorgesehen.

## Einmaliger Einstieg mit älterem Agenten

Ältere Agenten ohne diese Funktion können den Wechsel nicht selbst entgegennehmen. Ein Administrator kann die geprüfte Datei `src/Update/IsolatedAgentUpdate.php` aus diesem Commit außerhalb des Webroots bereitstellen. Auf dem Zielserver im Projektverzeichnis mit dem PHP der Website starten. Als erstes Argument eine lokale Composer-PHAR oder die ausführbare PHP-Datei von Composer verwenden. Der Contao-Manager als Composer-Treiber erfordert die Unterstützung eines separaten Arbeitsverzeichnisses.

```sh
php /privat/IsolatedAgentUpdate.php /privat/composer.phar
```

Der erste Aufruf erstellt nur eine Vorschau. Bei `current=true` ist kein Wechsel erforderlich. Quelle und Ziel prüfen. In maintend eine neue vollständige Sicherung der Installation anlegen. Innerhalb von 30 Minuten mit der ausgegebenen SHA-256-Prüfsumme, der Sicherungs-ID und der System-ID derselben Installation ausführen.

```sh
php /privat/IsolatedAgentUpdate.php /privat/composer.phar PRUEFSUMME SICHERUNGS_ID SYSTEM_ID
```

Währenddessen keine weiteren Composer- oder Manager-Aufträge starten. Bei abweichendem Plan erneut prüfen. Bei einem Fehler nach Beginn der Installation bleibt die Wartungsseite bestehen. Sicherungs-ID aufbewahren, Paketstand prüfen, bei Bedarf Projekt und Datenbank aus der Sicherung wiederherstellen. Anschließend Synchronisation, Paketprüfung, Systemprotokoll und Frontend prüfen.

Nur Produktionsinstallationen mit regulärem vendor-Verzeichnis, vollständigen Composer-Metadaten und funktionierendem Zugriff auf das private Repository werden unterstützt. Abweichende Pakete, zusätzliche installierte Entwicklungspakete oder ein Wechsel von Fremdquellen müssen separat geklärt werden. Es werden keine Datenbankmigrationen ausgeführt. Nur für Agentenstände ohne erforderliche Schemaänderungen verwenden. Ein Backup-Rollback kann je nach Konfiguration den Management-Agenten bewahren. Vor einem Downgrade den tatsächlichen Agentenstand prüfen.

## Plugin-Freigaben in der Zentrale

Core und Pro der Zentrale sowie der Agent auf der Zielinstallation müssen die Funktion unterstützen. Nach dem Agentenwechsel die Systemdaten synchronisieren. Der Agent meldet dann die Fähigkeit `composer_plugins`.

1. **Update prüfen** liest die Projektregeln aus `composer.json` und vergleicht sie mit den benötigten Produktionsplugins in `composer.lock`. Fehlt eine Freigabe, stoppt die Vorschau vor der Installation. Die Website bleibt online.
2. **Wartung und Pakete prüfen** zeigt bei übereinstimmenden Paketen und inaktiver Wartung die fehlenden Freigaben mit Versionsnummer an. Den Vorschlag für die angezeigte Domain prüfen.
3. **Plugins freigeben** einmal bestätigen. Die Zentrale prüft den Vorschlag erneut und erstellt die vollständige Sicherung. Bei zehn erfolgreichen Sicherungen greift die normale Aufbewahrungsregel. Der Agent prüft beide Archive, Projektstand, Plugin-Quellen und Dateien. In einem privaten Verzeichnis testet er die Freigabe mit einem Offline-Testlauf von Composer. Nur wenn die erwarteten Klassen geladen werden und keine Paketänderung ansteht, ergänzt er die Projektregeln. Die Freigabe gilt dauerhaft für den Paketnamen, einschließlich künftiger Versionen.
4. **Updateplan neu prüfen** erstellt einen neuen Paketplan. Die Freigabe startet keine Installation, keine Wartungsseite und keine Datenbankmigration. Die Sicherheitsprüfung ist ein eigener Vorgang.

Der Freigabedialog unterstützt derzeit `contao-components/installer` 1.4.1 und `contao/manager-plugin` 2.13.6. Eine vorhandene Freigabe bleibt auch bei anderen Versionen gültig. Für weitere Versionen muss der geprüfte Stand in `ComposerPluginGrant::VERIFIED` ergänzt werden. Vorher den offiziellen Quellstand, die Plugin-Klassen und den Dateiinhalt prüfen. Fehlende Regeln für Fremdplugins, zweifelhafte Quellen, abweichende Pakete und explizite Sperren erfordern eine manuelle Prüfung. Optionale Plugins und Entwicklungspakete erhalten keine neue Freigabe.

Die Zentrale sendet nur den bestätigten Plan und die Sicherungs-ID an den Agenten. Die Bestätigung gilt zehn Minuten und ist an Sitzung, Installation, System-ID und unveränderten Projektstand gebunden. Bei einem Fehler den Paketstand erneut prüfen und die Sicherung aufbewahren. Alte Agenten erhalten durch eine Aktualisierung der Zentrale allein keine zusätzlichen Rechte.

## Sonderfall bei Contao-Komponenten

Falls Composer vorhandene Komponenten unter `assets/` zusätzlich installieren will, den Plan verwerfen. Für `contao-components/installer` wertet der Agent die Regeln unter `config.allow-plugins` in der Projektdatei `composer.json` aus. Wie bei Composer zählt die erste passende Regel. Eine Gruppenfreigabe wie `contao-components/*` gilt auch für den Installer. Eine vorherige Sperre hat Vorrang. Im temporären Installationsplan darf höchstens dieser eine Installer laufen. Alle übrigen Plugins bleiben dort abgeschaltet.

Fehlt die Freigabe, bleibt die automatische Prüfung ohne Plugins. Nach Prüfung des installierten Plugins kann ein Administrator mit `--contao-installer` ausschließlich `contao-components/installer` für die lokale Installationsprüfung und die bestätigte Ausführung zulassen. Eine ausdrückliche Sperre bleibt auch mit dieser Option bestehen. Das temporäre Manifest ändert keine dauerhaften Plugin-Berechtigungen.

Bei öffentlichen Repositories kann `--skip-project-auth` die lokale auth.json für diesen Vorgang auslassen. Andere Quellen wie COMPOSER_AUTH können weiterhin aktiv sein. Die Datei weder umbenennen noch löschen. Beide Optionen müssen bei Vorschau und Bestätigung gleich sein. Beispiel für eine reine Vorschau

```sh
php /privat/IsolatedAgentUpdate.php /usr/bin/composer --contao-installer --skip-project-auth
```
