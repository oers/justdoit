# Staubsauger-Push

Person A richtet ein Gerät als „Staubsauger“ ein. Person B bekommt einen Link und kann Aufträge schicken, die bei A als Push-Benachrichtigung ankommen.

## Installation

1. Alle Dateien in ein Verzeichnis auf dem Webserver kopieren. **HTTPS ist Pflicht**, sonst gibt es kein Web Push.
2. In `api.php` am besten `DATA_DIR` auf ein Verzeichnis außerhalb des Webroots legen. Sonst ist nichts zu konfigurieren.
3. Der PHP-Prozess muss in `DATA_DIR` schreiben dürfen. Die VAPID-Schlüssel werden beim ersten Aufruf automatisch erzeugt.
4. Mit nginx und `DATA_DIR` im Webroot: `location ^~ /pfad/data/ { deny all; }` setzen (die `.htaccess` gilt nur für Apache).

Voraussetzungen: PHP 7.4+ mit `openssl` und `curl`. Composer wird nicht gebraucht.

## Ablauf

- A öffnet die Seite und tippt auf „Ich bin der Staubsauger“. Danach Benachrichtigungen erlauben und den Link teilen.
- B öffnet den Link (`…/#c=<id>`) und schickt einen Auftrag.
- Der Server schickt A einen leeren, VAPID-signierten Push. Der Service Worker holt den Text dann über `api.php?action=pending` ab und zeigt ihn an.

## Hinweise

- iPhone/iPad (ab iOS 16.4): A muss die Seite über „Zum Home-Bildschirm“ hinzufügen und von dort öffnen. B braucht das nicht.
- Wer den Link kennt, kann Aufträge schicken. Den Link also nur mit Leuten teilen, die das dürfen.
- Datenschutz: Es werden keine Konten, Mail-Adressen oder Telefonnummern gespeichert. Pro Staubsauger speichert der Server nur den Gerätenamen, die Push-Adresse des Browsers und die letzten 50 Aufträge. Der Absendername ist optional.
- Ein Auftrag geht nie verloren, auch wenn der Push fehlschlägt: Er steht dann im Verlauf auf A's Seite.
