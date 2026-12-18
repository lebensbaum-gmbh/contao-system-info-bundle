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

## Sonderfall bei Contao-Komponenten

Falls Composer vorhandene Komponenten unter assets/ zusätzlich installieren will, den Plan verwerfen. Nach Prüfung des installierten Plugins kann ein Administrator mit `--contao-installer` ausschließlich `contao-components/installer` für die Installationsprüfung und die bestätigte Ausführung zulassen. Das temporäre Manifest ändert keine dauerhaften Plugin-Berechtigungen. Bei gesetzter Projektfreigabe für genau dieses Plugin wird sie automatisch berücksichtigt.

Bei öffentlichen Repositories kann `--skip-project-auth` die lokale auth.json für diesen Vorgang auslassen. Andere Quellen wie COMPOSER_AUTH können weiterhin aktiv sein. Die Datei weder umbenennen noch löschen. Beide Optionen müssen bei Vorschau und Bestätigung gleich sein. Beispiel für eine reine Vorschau

```sh
php /privat/IsolatedAgentUpdate.php /usr/bin/composer --contao-installer --skip-project-auth
```
