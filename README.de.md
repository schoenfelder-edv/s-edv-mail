<p align="center">
  <img src=".github/assets/hero-de.svg" alt="Mail by Schönfelder EDV. Zuverlässig zustellen. Alles im Blick. SMTP-Versand, E-Mail-Protokoll und Zustellüberwachung für WordPress. Kostenlos, ohne Pro-Version." width="100%">
</p>

<p align="center">
  <a href="https://github.com/schoenfelder-edv/s-edv-mail/releases/latest"><img src="https://img.shields.io/github/v/release/schoenfelder-edv/s-edv-mail?label=release&color=0B1F3A" alt="Aktuelle Version"></a>
  <img src="https://img.shields.io/badge/WordPress-6.2%2B-0B1F3A" alt="WordPress ab 6.2">
  <img src="https://img.shields.io/badge/PHP-8.0%2B-0B1F3A" alt="PHP ab 8.0">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-22D3BD" alt="Lizenz GPL-2.0-or-later"></a>
  <a href="https://github.com/schoenfelder-edv/s-edv-mail/actions/workflows/ci.yml"><img src="https://github.com/schoenfelder-edv/s-edv-mail/actions/workflows/ci.yml/badge.svg" alt="Prüfungen"></a>
</p>

<p align="center">
  <a href="https://schoenfelder-edv.de/s-edv-mail/"><strong>Website</strong></a> ·
  <a href="#funktionen"><strong>Funktionen</strong></a> ·
  <a href="#ein-blick-hinein"><strong>Ein Blick hinein</strong></a> ·
  <a href="#installation"><strong>Installation</strong></a> ·
  <a href="#sicherheit-mitarbeit-lizenz"><strong>Sicherheit</strong></a> ·
  <a href="README.md"><strong>English</strong></a>
</p>

WordPress verschickt seine E-Mails über die Mailfunktion des Webservers. Viele dieser E-Mails landen im Spam-Ordner oder kommen gar nicht an. Mail by Schönfelder EDV übergibt jede E-Mail stattdessen an den SMTP-Server Ihres Postfachs oder an einen Maildienst, führt ein Protokoll und erklärt jeden Fehler in einfachen Worten.

Alles, was dieses Plugin kann, gehört zum kostenlosen Plugin. Es gibt keine Pro-Version, keine Kaufaufforderung und keine Funktion, die hinter einem Lizenzschlüssel wartet.

Die englische [README.md](README.md) ist die maßgebliche Fassung. Diese Seite fasst das Wichtigste auf Deutsch zusammen.

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/features-de-dark.svg">
    <img src=".github/assets/features-de.svg" alt="Drei Wege zu senden. Jede E-Mail im Protokoll. Hilfe in klaren Worten. Ersatzweg und Regeln. Warteschlange und Alarme. Kostenlos, keine Pro-Version." width="100%">
  </picture>
</p>

<p align="center">
  <a href="https://youtu.be/qjhsiepb2rM"><img src=".github/assets/video-de.png" alt="Vorstellungsvideo von Mail by Schönfelder EDV auf YouTube ansehen, 1:20 Minuten" width="80%"></a>
  <br>
  <sub>Vorstellung auf YouTube · <a href="https://youtu.be/Y6G7WC_lVZU">English</a> · <a href="https://youtu.be/qjhsiepb2rM">Deutsch</a></sub>
  <br>
  <sub>20 kurze Videoanleitungen · <a href="https://www.youtube.com/playlist?list=PLdgkwAfJHDe8">English</a> · <a href="https://www.youtube.com/playlist?list=PLG3Moi9g_bB8">Deutsch</a></sub>
</p>

## Ein Blick hinein

<table>
  <tr>
    <td width="50%"><img src=".github/assets/showcase-1.png" alt="Einrichtung mit Versandweg, Anbieter, SMTP-Server, Port und Verschlüsselung"></td>
    <td width="50%"><img src=".github/assets/showcase-2.png" alt="Eine fehlgeschlagene E-Mail mit der Erklärung, was passiert ist und was zu tun ist"></td>
  </tr>
  <tr>
    <td width="50%"><img src=".github/assets/showcase-3.png" alt="E-Mail-Protokoll mit dem Ergebnis jeder E-Mail"></td>
    <td width="50%"><img src=".github/assets/showcase-4.png" alt="Berichte mit E-Mails pro Tag, Fehlern und Zustellrückmeldungen"></td>
  </tr>
</table>

Die Bilder zeigen die englische Oberfläche. Das Plugin selbst ist vollständig auf Deutsch übersetzt.

## Funktionen

### Drei Wege zu senden

| Weg | Für wen |
| --- | --- |
| SMTP-Server | Das Postfach beim Hoster, Microsoft 365, Gmail und jeder andere SMTP-Server. Voreinstellungen für 23 Anbieter tragen Server, Port und Verschlüsselung ein. |
| Maildienst über HTTPS | Brevo, Mailgun, SendGrid, Postmark, Mailjet, SMTP2GO und Resend mit einem API-Schlüssel. Funktioniert auch, wenn der Hoster Mail-Ports sperrt. |
| Webserver ohne SMTP | E-Mails gehen hinaus wie ohne das Plugin, aber mit Protokoll, Warteschlange und Alarmen. |

### Leichter Einstieg

- Übernimmt die Verbindung aus WP Mail SMTP, FluentSMTP, Post SMTP oder Easy WP SMTP mit einem Klick, samt Passwort, soweit es lesbar ist. Es wird verschlüsselt gespeichert und nur für denselben Server genutzt.
- Prüft SPF und DMARC der Absender-Domain, bei bekannten Anbietern auch DKIM, und sagt in einfachen Worten, was fehlt.
- Eine Anleitung für alle ohne SMTP-Zugang führt Schritt für Schritt zu einem Maildienst.
- Ein Hilfefenster neben den Einstellungen erklärt jedes Thema und führt zu einer kurzen [Videoanleitung](https://www.youtube.com/playlist?list=PLG3Moi9g_bB8) auf Deutsch oder [Englisch](https://www.youtube.com/playlist?list=PLdgkwAfJHDe8). Vor dem Klick wird nichts von YouTube geladen.

### Versand

- STARTTLS und SSL/TLS. Bei beiden wird das Zertifikat des Servers immer geprüft.
- Anmeldung mit Benutzername und Passwort oder mit einem Google- oder Microsoft-Konto über OAuth 2.0 (ab WordPress 6.9).
- Absenderadresse und Absendername für alle E-Mails, auf Wunsch erzwungen.
- Geführte Einrichtung in nummerierten Schritten: Der Versand ist mit dem ersten Speichern an, eine Absenderadresse wird vorgeschlagen, und die Seite führt direkt zur Test-E-Mail.
- Test-E-Mail, die Schritt für Schritt zeigt, wie weit sie gekommen ist. Sie prüft immer die Hauptverbindung, ohne Ersatzverbindung und ohne Regeln. Ein bestandener Test heißt also wirklich, dass die Hauptverbindung funktioniert.
- Eine gespeicherte Verbindung lässt sich mit einer Auswahl zur Hauptverbindung machen. Die bisherige Hauptverbindung bleibt als weitere Verbindung erhalten.

### Hilfe, wenn etwas scheitert

- Jeder Fehler wird in einfachen Worten erklärt: was passiert ist, an welchem Schritt und was jetzt zu tun ist.
- Typische Fälle werden erkannt, zum Beispiel ein fehlendes App-Passwort, ein gesperrter Port, ein falscher Servername, eine nicht bestätigte Absenderadresse, eine Sendegrenze oder ein noch nicht freigeschaltetes Konto.
- Dieselbe Erklärung steht bei der Test-E-Mail, im E-Mail-Protokoll und im Website-Zustand.
- Die technische Antwort des Servers lässt sich aufklappen und an den Anbieter weitergeben.

### Zuverlässigkeit

- Weitere Verbindungen und eine Ersatzverbindung, die übernimmt, wenn der Versand scheitert, bevor die E-Mail übergeben wurde, zum Beispiel wenn der Server nicht erreichbar ist, die Anmeldung ablehnt oder den Absender zurückweist.
- Regeln: nach Betreff, Inhalt, sendendem Plugin, Absender, Empfänger oder Empfängerdomain über eine gewählte Verbindung senden. Jede Bedingung erklärt, was sie prüft, installierte Plugins stehen in einer Liste, unpassende Werte werden gemeldet, und das E-Mail-Protokoll nennt die Regel, die den Weg gewählt hat.
- Warteschlange, die im Hintergrund sendet, und eine Sendegrenze je Minute, Stunde, Tag, Woche oder Monat. E-Mails über der Grenze warten verschlüsselt auf einen späteren Zeitraum, auch wenn die Warteschlange aus ist. Die Zeiträume sind fest und richten sich nach UTC. E-Mails von WordPress gehen zuerst, dann die von Shops, alle anderen Absender kommen abwechselnd dran. Hinweise auf Kommentare und neue Registrierungen warten mit den anderen Absendern. Ist der Mailserver nicht erreichbar, wird eine wartende E-Mail innerhalb von etwa zwei Stunden bis zu fünfmal erneut versucht. Das gilt auch, wenn der Server sie nur vorübergehend ablehnt. Nennt ein Maildienst eine längere Pause, wird sie eingehalten. Ist unklar, ob der Server die E-Mail angenommen hat, wird sie nicht wiederholt.
- Alarme bei fehlgeschlagenen E-Mails per E-Mail, Slack, Microsoft Teams, Discord, Telegram, Webhook oder SMS (Twilio). Die Testnachricht jedes Kanals erklärt, was fehlt, zum Beispiel dass im Chat mit dem Telegram-Bot noch niemand auf „Starten“ getippt hat.
- Export und Import aller Einstellungen als eine Datei, verschlüsselt mit einer eigenen Passphrase.
- Prüfung im Website-Zustand und ein Wochenbericht per E-Mail.
- Testkopien bleiben still: Ändert sich die Adresse der Website, werden E-Mails zurückgehalten, bis klar ist, ob es eine Testkopie oder ein Umzug ist. Passwort-Mails gehen weiter hinaus. Von einer Website, die als Testkopie markiert ist, gehen nur Test-E-Mails und Passwort-Mails für Administratoren.
- Adressen, die es laut Maildienst nicht gibt, bekommen keine E-Mails mehr, bis jemand sie freigibt, außer Passwort- und Test-E-Mails. Dafür muss die Zustellrückmeldung eingerichtet sein.

### E-Mail-Protokoll

- Protokoll mit Zeit, Adressen samt Cc, Bcc und Antwortadressen, Betreff, Ergebnis, sendendem Plugin, Verbindung und bei WooCommerce der Bestellnummer jeder E-Mail. Diese Angaben sind nicht verschlüsselt. Von Anhängen steht dort nur die Anzahl.
- Auf Wunsch ein Archiv von Inhalt und Anhängen, verschlüsselt gespeichert.
- Ansehen, drucken, erneut senden, weiterleiten, als EML-Datei laden, als CSV exportieren.
- Automatisches Löschen nach 7 bis 365 Tagen. Solange das Plugin deaktiviert ist, läuft es nicht.
- Zustellrückmeldung (zugestellt, verzögert, unzustellbar) vom Maildienst über einen REST-Endpunkt.
- Berichte mit E-Mails pro Tag, Fehlern und Zustellrückmeldungen.
- Kachel im Dashboard mit den E-Mails der letzten sieben Tage.

### WooCommerce und MainWP

- WooCommerce: Jede Bestellung zeigt ihre E-Mails mit Zustand, und eine Schaltfläche nennt die passende E-Mail und sendet sie erneut an den Kunden. Auch wartende E-Mails stehen dort.
- MainWP: Zustand aller Websites sehen, Test-E-Mails senden, Aufbewahrungszeit und WordPress-Benachrichtigungen verteilen. Ab Werk aus, jede Website muss es zulassen. Würde eine kürzere Frist wartende E-Mails löschen, ist ihre Anzahl für jede Website zu bestätigen. Zugangsdaten, Empfänger und Inhalte werden nie übertragen.

### Datenschutz und Sicherheit

- Passwörter, Tokens und archivierte Inhalte werden mit libsodium verschlüsselt, bevor sie in die Datenbank gelangen.
- Ein gespeichertes Passwort geht nur an den Server, für den es eingetragen wurde.
- E-Mails von WordPress mit Links zum Zurücksetzen, Bestätigungslinks oder Anmeldedaten werden nie archiviert und warten nie in der Warteschlange. Andere E-Mails, die solch einen Link nur im Text tragen, werden nicht archiviert, warten aber wie alle anderen in der Warteschlange.
- Angebunden an die WordPress-Werkzeuge für Auskunft und Löschung personenbezogener Daten. Eine Löschung leert die Protokolldaten jeder E-Mail an diese Person für alle Empfänger, und eine wartende E-Mail geht dann an niemanden.
- Das Messen von Öffnungen und Klicks ist ab Werk aus und braucht die Einwilligung des Empfängers. Ein Öffnungssignal beweist nicht, dass jemand die E-Mail gelesen hat. Ein anderes Plugin markiert dafür seine E-Mail mit dem Header `X-S-EDV-Mail-Analytics: yes` und bestätigt die Einwilligung über den Filter `s_edv_mail_tracking_consent`. Gemessen werden nur HTML-E-Mails an genau einen Empfänger auf Websites mit HTTPS.
- Das Plugin nimmt keinen Kontakt zu einem Server des Entwicklers auf und sammelt keine Nutzungsdaten.

### Sprachen

Englisch, Deutsch (auch in der Sie-Form), Französisch, Spanisch, Italienisch und Niederländisch sind enthalten.

## Voraussetzungen

- WordPress 6.2 oder neuer
- PHP 8.0 oder neuer mit der Erweiterung sodium

## Installation

1. [`s-edv-mail.zip`](https://github.com/schoenfelder-edv/s-edv-mail/releases/latest/download/s-edv-mail.zip) laden. Der Link führt immer zur neuesten Version.
2. In WordPress unter Plugins, Plugin hinzufügen, Plugin hochladen die Zip-Datei wählen und das Plugin aktivieren.
3. S-EDV Mail im Menü öffnen und den nummerierten Schritten folgen: Versandart, Absender, Test-E-Mail.

Ein Update geht genauso: die neue Zip-Datei hochladen und bestätigen, dass WordPress die installierte Version ersetzt. Die Einstellungen bleiben erhalten.

## Einstellungen in der wp-config.php

| Konstante | Wirkung |
| --- | --- |
| `S_EDV_MAIL_PASSWORD` | Ersetzt das gespeicherte SMTP-Passwort der Hauptverbindung. |
| `S_EDV_MAIL_HOST` | Legt den SMTP-Server der Hauptverbindung fest. In einem Netzwerk und auf Websites mit `DISALLOW_FILE_MODS` wird `S_EDV_MAIL_PASSWORD` nur für den hier oder in den Netzwerkvorgaben genannten Server verwendet. |
| `S_EDV_MAIL_API_KEY` | Ersetzt den gespeicherten API-Schlüssel des Maildienstes der Hauptverbindung. |
| `S_EDV_MAIL_API_SERVICE` | Nennt den Maildienst, zu dem der Schlüssel gehört, zum Beispiel `brevo`. In einem Netzwerk und auf Websites mit `DISALLOW_FILE_MODS` wird der Schlüssel nur für diesen Dienst verwendet. Ohne die Angabe wird der Schlüssel dort nicht verwendet, und E-Mails schlagen fehl, solange im Plugin kein Schlüssel gespeichert ist. |
| `S_EDV_MAIL_USERNAME` | Legt den Benutzernamen der Hauptverbindung fest, egal welchen Server sie nutzt. |
| `S_EDV_MAIL_KEY` | Eigener Schlüssel für die Verschlüsselung: 32 zufällige Bytes, Base64-kodiert. Ohne ihn wird der Schlüssel aus den WordPress-Schlüsseln und Salts abgeleitet. |

## WP-CLI

```bash
wp s-edv-mail test admin@example.com
```

Sendet die Test-E-Mail über die Hauptverbindung und listet die Schritte des Versuchs auf. Wird die E-Mail nicht angenommen, erklärt der Befehl, was passiert ist und was jetzt zu tun ist, und endet mit einem Fehler. Damit eignet er sich für Skripte und für die Überwachung. Mit `--technical` gibt er zusätzlich die rohe Antwort des Mailservers aus.

## Multisite

Das Plugin lässt sich für ein ganzes Netzwerk aktivieren. Jede Website hat eigene Einstellungen und ein eigenes Protokoll, der Netzwerk-Administrator kann Vorgaben für den Server setzen.

Nur Netzwerk-Administratoren sehen das Plugin, seine Einstellungen und das E-Mail-Protokoll. Mit einem Schalter in den Netzwerkeinstellungen können sie es den Administratoren der Websites überlassen. Diese können dann nur die Mail-Ports 25, 465, 587, 2465, 2525 und 2587 verwenden, und alle E-Mails ihrer Website, auch die mit Links zum Zurücksetzen, laufen über den Server, den sie wählen. Dieselbe Portliste gilt auf Websites mit `DISALLOW_FILE_MODS`, der Filter `s_edv_mail_ports` ändert sie. Dort muss der Mailserver außerdem im Internet stehen: ein privates Netz und die lokalen Adressen des eigenen Servers wie 127.0.0.1 brauchen `S_EDV_MAIL_HOST`, die Netzwerkvorgaben oder den Filter `s_edv_mail_allow_private_host`. In einem Netzwerk bleibt das so, wenn der Schalter wieder ausgeschaltet wird, denn die von den Website-Administratoren gewählten Server sind weiter gespeichert. Die öffentliche Adresse des eigenen Servers ist erlaubt, weil viele Websites einen Mailserver auf derselben Maschine nutzen. Ein Mailserver dort sollte von seiner eigenen öffentlichen Adresse keine E-Mails ohne Anmeldung annehmen. Wird eine Website aus dem Netzwerk gelöscht, werden ihr Protokoll, ihr Archiv und ihre Warteschlange mit gelöscht, sofern das Plugin für das ganze Netzwerk aktiviert ist. Ist es nur auf einzelnen Websites aktiviert, bleiben die Tabellen einer gelöschten Website bis zur Deinstallation des Plugins bestehen.

## Externe Dienste

Das Plugin verbindet sich nur mit Diensten, die Sie selbst einrichten: mit Ihrem SMTP-Server, einem der sieben Maildienste, Google oder Microsoft für die OAuth-Anmeldung und den Alarmkanälen. Die Prüfung der DNS-Einträge fragt den Nameserver Ihres Webservers. Welche Daten wohin gehen, steht mit den Nutzungsbedingungen und Datenschutzerklärungen jedes Dienstes im Abschnitt „External services“ der [readme.txt](readme.txt).

## Qualitätsprüfung

Jede Version wird vor der Veröffentlichung geprüft: mit Testläufen in unserem eigenen Testlabor auf vier Kombinationen von WordPress, PHP und Datenbank, mit dem offiziellen Plugin Check von WordPress.org und mit einer Sicherheitsprüfung des Quelltexts. Diese Testskripte brauchen einen eigenen Mailserver und gehören nicht zu diesem Repository. Der Workflow hier prüft die Syntax, führt die Funktionstests im Ordner `tests/` aus und baut das Paket. Einzelheiten stehen in der englischen README.

## Sicherheit, Mitarbeit, Lizenz

- Sicherheitslücken bitte vertraulich über [Report a vulnerability](https://github.com/schoenfelder-edv/s-edv-mail/security/advisories/new) melden, nicht in einem öffentlichen Issue. Nur der Betreuer sieht die Meldung, und ein Fix kann erscheinen, bevor das Problem bekannt wird. Details in [SECURITY.md](SECURITY.md).
- Fehlerberichte, Übersetzungen und Pull Requests sind willkommen, siehe [CONTRIBUTING.md](CONTRIBUTING.md) und den [Verhaltenskodex](CODE_OF_CONDUCT.md). Änderungen stehen im [CHANGELOG.md](CHANGELOG.md).
- Lizenz: Der Code ist freie Software unter GPL-2.0-or-later, siehe [LICENSE](LICENSE).
- Name und Logo: „Mail by Schönfelder EDV“, „S-EDV Mail“ und das Logo sind Kennzeichen von Schönfelder EDV. Die GPL gilt für den Code und gibt kein Recht, sie zu nutzen. Eine Abspaltung oder geänderte Fassung braucht einen eigenen Namen und ein eigenes Logo und darf nicht so wirken, als käme sie von diesem Projekt.
- Grafiken außerhalb des Plugins: Die Grafiken in `.github/assets/` und `.wordpress-org/` (Banner, Symbole, Funktionskacheln, Screenshots, Schaufensterbilder und Videovorschauen) gehören nicht zum Plugin und stehen nicht unter der GPL. © Schönfelder EDV, alle Rechte vorbehalten.

Brevo, Mailgun, SendGrid, Postmark, Mailjet, SMTP2GO, Resend, Google, Microsoft, Slack, Discord, Telegram, Twilio, WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP, WooCommerce und MainWP sind Namen ihrer Inhaber. Dieses Projekt ist nicht mit ihnen verbunden.

Entwicklung: [Schönfelder EDV](https://schoenfelder-edv.de/), Marcel Schönfelder, Dresden
