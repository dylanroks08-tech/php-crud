<?php
declare(strict_types=1);

session_start();

$databaseConfig = require __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
$databaseName = $databaseConfig['database'];
$databasePort = filter_var(
    $databaseConfig['port'],
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 65535]]
);

if (!preg_match('/\A[a-zA-Z0-9_]+\z/', $databaseName) || $databasePort === false) {
    throw new RuntimeException('De MySQL-databasenaam of -poort in config.php is ongeldig.');
}

$connectionOptions = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
$serverDsn = sprintf(
    'mysql:host=%s;port=%d;charset=utf8mb4',
    $databaseConfig['host'],
    $databasePort
);

try {
    try {
        $database = new PDO(
            $serverDsn . ';dbname=' . $databaseName,
            $databaseConfig['username'],
            $databaseConfig['password'],
            $connectionOptions
        );
    } catch (PDOException $exception) {
        if ((int) ($exception->errorInfo[1] ?? 0) !== 1049) {
            throw $exception;
        }

        $serverConnection = new PDO(
            $serverDsn,
            $databaseConfig['username'],
            $databaseConfig['password'],
            $connectionOptions
        );
        $serverConnection->exec(
            sprintf(
                'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                $databaseName
            )
        );
        $database = new PDO(
            $serverDsn . ';dbname=' . $databaseName,
            $databaseConfig['username'],
            $databaseConfig['password'],
            $connectionOptions
        );
    }

    $database->exec(
        'CREATE TABLE IF NOT EXISTS matches (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            team_one VARCHAR(80) NOT NULL,
            team_two VARCHAR(80) NOT NULL,
            score_one BIGINT UNSIGNED NOT NULL DEFAULT 0,
            score_two BIGINT UNSIGNED NOT NULL DEFAULT 0,
            tournament_round VARCHAR(80) NOT NULL,
            match_date DATE NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT \'Gepland\',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
} catch (PDOException $exception) {
    error_log('Game tournament MySQL initialization failed: ' . $exception->getMessage());
    http_response_code(500);
    exit('MySQL-verbinding mislukt. Controleer of MySQL in XAMPP actief is en de instellingen in config.php kloppen.');
}

$database->exec(
    'CREATE TABLE IF NOT EXISTS app_migrations (
        migration VARCHAR(100) NOT NULL PRIMARY KEY,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

$legacyDatabasePath = __DIR__ . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'scoreboard.sqlite';
$migrationName = 'sqlite-matches-v1';
$migrationCheck = $database->prepare('SELECT 1 FROM app_migrations WHERE migration = :migration');
$migrationCheck->execute(['migration' => $migrationName]);

if (!$migrationCheck->fetchColumn() && is_file($legacyDatabasePath)) {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        error_log('SQLite scoreboard data was not migrated because PDO SQLite is unavailable.');
    } else {
        $legacyDatabase = new PDO('sqlite:' . $legacyDatabasePath);
        $legacyDatabase->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacyDatabase->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $legacyTableExists = $legacyDatabase->query(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'matches'"
        )->fetchColumn();

        $database->beginTransaction();
        $migrationInsert = $database->prepare(
            'INSERT IGNORE INTO app_migrations (migration) VALUES (:migration)'
        );
        $migrationInsert->execute(['migration' => $migrationName]);

        if ($migrationInsert->rowCount() === 1 && $legacyTableExists) {
            $legacyMatches = $legacyDatabase->query(
                'SELECT id, team_one, team_two, score_one, score_two, tournament_round, match_date, status
                 FROM matches ORDER BY id'
            )->fetchAll();

            if ($legacyMatches !== [] && (int) $database->query('SELECT COUNT(*) FROM matches')->fetchColumn() === 0) {
                $insertMatch = $database->prepare(
                    'INSERT INTO matches
                        (id, team_one, team_two, score_one, score_two, tournament_round, match_date, status)
                     VALUES
                        (:id, :team_one, :team_two, :score_one, :score_two, :tournament_round, :match_date, :status)'
                );
                foreach ($legacyMatches as $legacyMatch) {
                    $insertMatch->execute($legacyMatch);
                }
            } elseif ($legacyMatches !== []) {
                error_log('SQLite scoreboard migration skipped because the MySQL matches table is not empty.');
            }
        }

        $database->commit();
    }
}

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirectToScoreboard(): never
{
    header('Location: index.php');
    exit;
}

$error = '';
$success = $_SESSION['flash'] ?? '';
$submittedMatch = null;
unset($_SESSION['flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        $error = 'Je sessie is verlopen. Vernieuw de pagina en probeer het opnieuw.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'delete') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id === null || $id < 1) {
                $error = 'Ongeldige wedstrijd geselecteerd.';
            } else {
                $statement = $database->prepare('DELETE FROM matches WHERE id = :id');
                $statement->execute(['id' => $id]);
                if ($statement->rowCount() === 0) {
                    $error = 'Deze wedstrijd bestaat niet meer.';
                } else {
                    $_SESSION['flash'] = 'De wedstrijd is verwijderd.';
                    redirectToScoreboard();
                }
            }
        } elseif ($action === 'create' || $action === 'update') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            $teamOne = trim((string) ($_POST['team_one'] ?? ''));
            $teamTwo = trim((string) ($_POST['team_two'] ?? ''));
            $scoreOne = filter_var($_POST['score_one'] ?? null, FILTER_VALIDATE_INT);
            $scoreTwo = filter_var($_POST['score_two'] ?? null, FILTER_VALIDATE_INT);
            $round = trim((string) ($_POST['tournament_round'] ?? ''));
            $matchDate = trim((string) ($_POST['match_date'] ?? ''));
            $status = (string) ($_POST['status'] ?? '');
            $submittedMatch = [
                'team_one' => $teamOne,
                'team_two' => $teamTwo,
                'score_one' => $_POST['score_one'] ?? '',
                'score_two' => $_POST['score_two'] ?? '',
                'tournament_round' => $round,
                'match_date' => $matchDate,
                'status' => $status,
            ];
            $validStatuses = ['Gepland', 'Bezig', 'Afgelopen'];
            $parsedDate = DateTime::createFromFormat('!Y-m-d', $matchDate);
            $dateIsValid = $parsedDate !== false && $parsedDate->format('Y-m-d') === $matchDate;

            if ($teamOne === '' || $teamTwo === '' || $round === '') {
                $error = 'Vul beide spelers of teams en de toernooironde in.';
            } elseif (strlen($teamOne) > 80 || strlen($teamTwo) > 80 || strlen($round) > 80) {
                $error = 'Spelers-/teamnamen en toernooironde mogen maximaal 80 tekens bevatten.';
            } elseif ($scoreOne === false || $scoreOne < 0 || $scoreTwo === false || $scoreTwo < 0) {
                $error = 'Vul voor beide teams een geldige, niet-negatieve score in.';
            } elseif (!$dateIsValid) {
                $error = 'Vul een geldige wedstrijddatum in.';
            } elseif (!in_array($status, $validStatuses, true)) {
                $error = 'Selecteer een geldige wedstrijdstatus.';
            } elseif ($action === 'update' && ($id === false || $id === null || $id < 1)) {
                $error = 'Ongeldige wedstrijd geselecteerd.';
            } else {
                $values = [
                    'team_one' => $teamOne,
                    'team_two' => $teamTwo,
                    'score_one' => $scoreOne,
                    'score_two' => $scoreTwo,
                    'tournament_round' => $round,
                    'match_date' => $matchDate,
                    'status' => $status,
                ];

                if ($action === 'create') {
                    $statement = $database->prepare(
                        'INSERT INTO matches (team_one, team_two, score_one, score_two, tournament_round, match_date, status)
                         VALUES (:team_one, :team_two, :score_one, :score_two, :tournament_round, :match_date, :status)'
                    );
                    $statement->execute($values);
                    $_SESSION['flash'] = 'De wedstrijd is toegevoegd.';
                } else {
                    $values['id'] = $id;
                    $statement = $database->prepare(
                        'UPDATE matches
                         SET team_one = :team_one, team_two = :team_two, score_one = :score_one, score_two = :score_two,
                             tournament_round = :tournament_round, match_date = :match_date, status = :status
                         WHERE id = :id'
                    );
                    $statement->execute($values);
                    if ($statement->rowCount() === 0) {
                        $exists = $database->prepare('SELECT 1 FROM matches WHERE id = :id');
                        $exists->execute(['id' => $id]);
                        if (!$exists->fetchColumn()) {
                            $error = 'Deze wedstrijd bestaat niet meer.';
                        } else {
                            $_SESSION['flash'] = 'De wedstrijd is bijgewerkt.';
                        }
                    } else {
                        $_SESSION['flash'] = 'De wedstrijd is bijgewerkt.';
                    }
                }

                if ($error === '') {
                    redirectToScoreboard();
                }
            }
        } else {
            $error = 'Ongeldige actie.';
        }
    }
}

$editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);
$editingMatch = null;
if ($editId !== null && $editId !== false && $editId > 0) {
    $statement = $database->prepare('SELECT * FROM matches WHERE id = :id');
    $statement->execute(['id' => $editId]);
    $editingMatch = $statement->fetch() ?: null;
    if ($editingMatch === null) {
        $error = 'Deze wedstrijd bestaat niet meer.';
    }
}

$matches = $database->query(
    "SELECT * FROM matches
     ORDER BY CASE status WHEN 'Bezig' THEN 0 WHEN 'Gepland' THEN 1 ELSE 2 END,
              match_date ASC, id DESC"
)->fetchAll();
$totalMatches = count($matches);
$completedMatches = count(array_filter($matches, static fn (array $match): bool => $match['status'] === 'Afgelopen'));
$totalPoints = array_sum(array_map(
    static fn (array $match): int => (int) $match['score_one'] + (int) $match['score_two'],
    $matches
));
$formMatch = $submittedMatch ?? $editingMatch ?? [
    'team_one' => '',
    'team_two' => '',
    'score_one' => 0,
    'score_two' => 0,
    'tournament_round' => '',
    'match_date' => date('Y-m-d'),
    'status' => 'Gepland',
];
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#101812">
    <title>Game Toernooi Scoreboard</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<main class="page-shell">
    <header class="topbar">
        <a class="brand" href="index.php" aria-label="Scoreboard startpagina">
            <span class="brand-mark" aria-hidden="true">S</span>
            <span>GAME TOERNOOI<span class="brand-light"> / SCOREBOARD</span></span>
        </a>
        <span class="live-label"><span class="live-dot"></span> GAME TOERNOOI OVERZICHT</span>
    </header>

    <section class="hero">
        <div>
            <p class="eyebrow">HET PODIUM IS VAN JOU</p>
            <h1>Elke match.<br><span>Elke score.</span></h1>
            <p class="hero-copy">Houd spelers, teams en scores van je gametoernooi overzichtelijk bij.</p>
        </div>
        <div class="hero-decoration" aria-hidden="true">
            <span class="decoration-ball">✳</span>
            <span class="decoration-line"></span>
            <span class="decoration-number">01—∞</span>
        </div>
    </section>

    <section class="stats" aria-label="Toernooistatistieken">
        <article class="stat-card">
            <span class="stat-label">MATCHES</span>
            <strong><?= $totalMatches ?></strong>
            <span class="stat-note">in het toernooi</span>
        </article>
        <article class="stat-card">
            <span class="stat-label">AFGEROND</span>
            <strong><?= $completedMatches ?></strong>
            <span class="stat-note">matches afgerond</span>
        </article>
        <article class="stat-card stat-card-accent">
            <span class="stat-label">TOTALE PUNTEN</span>
            <strong><?= $totalPoints ?></strong>
            <span class="stat-note">gescoord in het toernooi</span>
        </article>
    </section>

    <?php if ($error !== ''): ?>
        <div class="notice notice-error" role="alert"><?= escape($error) ?></div>
    <?php endif; ?>
    <?php if ($success !== ''): ?>
        <div class="notice notice-success" role="status"><?= escape($success) ?></div>
    <?php endif; ?>

    <div class="content-grid">
        <section class="panel matches-panel">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">LIVE &amp; KOMEND</p>
                    <h2>Matches <span class="count-pill"><?= $totalMatches ?></span></h2>
                </div>
                <span class="heading-mark" aria-hidden="true">↘</span>
            </div>

            <?php if ($matches === []): ?>
                <div class="empty-state">
                    <span class="empty-icon" aria-hidden="true">＋</span>
                    <h3>Er staan nog geen matches op het scoreboard</h3>
                    <p>Voeg je eerste match toe en houd de scores van het toernooi hier bij.</p>
                </div>
            <?php else: ?>
                <div class="match-list">
                    <?php foreach ($matches as $match): ?>
                        <article class="match-card">
                            <div class="match-meta">
                                <span class="round-label"><?= escape($match['tournament_round']) ?></span>
                                <span class="status status-<?= strtolower($match['status']) ?>">
                                    <span class="status-dot"></span><?= escape($match['status']) ?>
                                </span>
                            </div>
                            <div class="match-main">
                                <div class="team team-left">
                                    <span class="team-name"><?= escape($match['team_one']) ?></span>
                                    <strong class="team-score"><?= (int) $match['score_one'] ?></strong>
                                </div>
                                <span class="versus">VS</span>
                                <div class="team team-right">
                                    <strong class="team-score"><?= (int) $match['score_two'] ?></strong>
                                    <span class="team-name"><?= escape($match['team_two']) ?></span>
                                </div>
                            </div>
                            <div class="match-footer">
                                <span><?= escape(date('d-m-Y', strtotime($match['match_date']))) ?></span>
                                <div class="match-actions">
                                    <a class="action-link" href="?edit=<?= (int) $match['id'] ?>">Bewerken <span aria-hidden="true">↗</span></a>
                                    <form method="post" class="inline-form" onsubmit="return confirm('Weet je zeker dat je deze wedstrijd wilt verwijderen?');">
                                        <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $match['id'] ?>">
                                        <button class="action-link delete-link" type="submit">Verwijderen</button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <aside class="panel form-panel" id="wedstrijd-formulier">
            <div class="section-heading">
                <div>
                    <p class="eyebrow"><?= $editingMatch !== null ? 'SCORE AANPASSEN' : 'NIEUWE MATCH' ?></p>
                    <h2><?= $editingMatch !== null ? 'Bewerk wedstrijd' : 'Score toevoegen' ?></h2>
                </div>
                <span class="form-icon" aria-hidden="true"><?= $editingMatch !== null ? '✎' : '+' ?></span>
            </div>

            <form method="post" class="score-form">
                <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="<?= $editingMatch !== null ? 'update' : 'create' ?>">
                <?php if ($editingMatch !== null): ?>
                    <input type="hidden" name="id" value="<?= (int) $editingMatch['id'] ?>">
                <?php endif; ?>

                <label for="team_one">Speler of team 1</label>
                <input id="team_one" name="team_one" type="text" maxlength="80" placeholder="bijv. Team Phoenix" value="<?= escape((string) $formMatch['team_one']) ?>" required>

                <div class="score-inputs">
                    <div>
                        <label for="score_one">Score</label>
                        <input id="score_one" name="score_one" type="number" min="0" step="1" value="<?= escape((string) $formMatch['score_one']) ?>" required>
                    </div>
                    <span class="score-separator" aria-hidden="true">—</span>
                    <div>
                        <label for="score_two">Score</label>
                        <input id="score_two" name="score_two" type="number" min="0" step="1" value="<?= escape((string) $formMatch['score_two']) ?>" required>
                    </div>
                </div>

                <label for="team_two">Speler of team 2</label>
                <input id="team_two" name="team_two" type="text" maxlength="80" placeholder="bijv. Team Nova" value="<?= escape((string) $formMatch['team_two']) ?>" required>

                <label for="tournament_round">Toernooironde</label>
                <input id="tournament_round" name="tournament_round" type="text" maxlength="80" placeholder="bijv. Halve finale" value="<?= escape((string) $formMatch['tournament_round']) ?>" required>

                <div class="form-row">
                    <div>
                        <label for="match_date">Datum</label>
                        <input id="match_date" name="match_date" type="date" value="<?= escape((string) $formMatch['match_date']) ?>" required>
                    </div>
                    <div>
                        <label for="status">Status</label>
                        <select id="status" name="status" required>
                            <?php foreach (['Gepland', 'Bezig', 'Afgelopen'] as $statusOption): ?>
                                <option value="<?= escape($statusOption) ?>" <?= $formMatch['status'] === $statusOption ? 'selected' : '' ?>><?= escape($statusOption) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <button class="submit-button" type="submit">
                    <?= $editingMatch !== null ? 'Wijzigingen opslaan' : 'Wedstrijd toevoegen' ?>
                    <span aria-hidden="true">↗</span>
                </button>
                <?php if ($editingMatch !== null): ?>
                    <a class="cancel-link" href="index.php">Annuleren</a>
                <?php endif; ?>
            </form>
            <p class="form-footnote"><span aria-hidden="true">✳</span> Iedere match telt. Houd de scores actueel.</p>
        </aside>
    </div>

    <footer class="page-footer">
        <span>GEMAAKT VOOR HET SPEL</span>
        <span>HOUD DE SCORE BIJ <span class="footer-star" aria-hidden="true">✳</span></span>
    </footer>
</main>
</body>
</html>
