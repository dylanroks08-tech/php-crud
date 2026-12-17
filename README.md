# Toernooi Scoreboard

Een Nederlandstalige CRUD-app voor matches in een game-toernooi. Je kunt spelers of teams, scores, rondes en statussen toevoegen, bekijken, bewerken en verwijderen.

## Starten met XAMPP

1. Zet deze projectmap in `C:\xampp2\htdocs`.
2. Start Apache vanuit het XAMPP Control Panel.
3. Open `http://localhost/php%20crud/` in je browser.

Start ook MySQL vanuit het XAMPP Control Panel. Bij de eerste keer openen maakt de app automatisch de MySQL-database `game_tournament` en de tabel `matches` aan. PHP moet zijn voorzien van PDO MySQL; deze extensie is bij XAMPP doorgaans beschikbaar.

Standaard gebruikt de app de lokale XAMPP-instellingen: host `127.0.0.1`, poort `3306`, gebruiker `root` en geen wachtwoord. Pas deze aan in `config.php` of stel de omgevingsvariabelen `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` en `DB_PASS` in als jouw MySQL-installatie andere gegevens gebruikt. De MySQL-gebruiker moet tabellen kunnen aanmaken en, als de database nog niet bestaat, databases kunnen aanmaken.

Scores die eerder in `storage/scoreboard.sqlite` zijn opgeslagen, worden eenmalig naar MySQL overgezet zodra de verbinding werkt. De oude SQLite-back-up blijft bewaard.
