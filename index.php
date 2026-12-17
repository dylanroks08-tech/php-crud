<?php
session_start();
$config = require __DIR__ . '/config.php';
$name = $config['database'];
$port = filter_var($config['port'], FILTER_VALIDATE_INT);

if (!preg_match('/\A[a-zA-Z0-9_]+\z/', $name) || !$port) {
    exit('Ongeldige database-instellingen in config.php.');
}

$dsn = "mysql:host={$config['host']};port={$port};charset=utf8mb4";
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
try {
    $db = new PDO($dsn, $config['username'], $config['password'], $options);
    $db->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db->exec("USE `$name`");
    $db->exec("CREATE TABLE IF NOT EXISTS accounts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        email VARCHAR(254) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    exit('Start MySQL in XAMPP en controleer config.php.');
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
function h(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function post(string $key): string { return is_string($_POST[$key] ?? null) ? $_POST[$key] : ''; }

$error = '';
$submitted = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    $id = filter_var(post('id'), FILTER_VALIDATE_INT);
    if (!hash_equals($_SESSION['csrf'], post('csrf'))) {
        http_response_code(403);
        $error = 'Ververs de pagina en probeer opnieuw.';
    } elseif ($action === 'delete') {
        if (!$id || $id < 1) $error = 'Account niet gevonden.';
        else {
            $query = $db->prepare('DELETE FROM accounts WHERE id = ?');
            $query->execute([$id]);
            if ($query->rowCount()) { header('Location: index.php'); exit; }
            $error = 'Account niet gevonden.';
        }
    } elseif ($action === 'create' || $action === 'update') {
        $accountName = trim(post('name'));
        $email = trim(post('email'));
        $password = post('password');
        $submitted = ['name' => $accountName, 'email' => $email];

        if (!$accountName || strlen($accountName) > 80 || !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            strlen($email) > 254 || ($action === 'create' && !$password) || strlen($password) > 4096) {
            $error = 'Controleer je naam, e-mailadres en wachtwoord.';
        } elseif ($action === 'update' && (!$id || $id < 1)) {
            $error = 'Account niet gevonden.';
        } else {
            $values = [$accountName, $email, $password === '' ? null : password_hash($password, PASSWORD_DEFAULT)];
            $sql = $action === 'create'
                ? 'INSERT INTO accounts (name, email, password_hash) VALUES (?, ?, ?)'
                : 'UPDATE accounts SET name = ?, email = ?, password_hash = COALESCE(?, password_hash) WHERE id = ?';
            if ($action === 'update') $values[] = $id;
            try {
                $query = $db->prepare($sql);
                $query->execute($values);
                if ($action === 'update' && !$query->rowCount()) {
                    $check = $db->prepare('SELECT id FROM accounts WHERE id = ?');
                    $check->execute([$id]);
                    if (!$check->fetch()) $error = 'Account niet gevonden.';
                }
                if (!$error) {
                    header('Location: index.php');
                    exit;
                }
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') throw $e;
                $error = 'Dit e-mailadres is al in gebruik.';
            }
        }
    } else {
        $error = 'Ongeldige actie.';
    }
}

$editId = filter_var($_GET['edit'] ?? '', FILTER_VALIDATE_INT);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'update') $editId = $id;
$editing = null;
if ($editId && $editId > 0) {
    $query = $db->prepare('SELECT id, name, email FROM accounts WHERE id = ?');
    $query->execute([$editId]);
    $editing = $query->fetch() ?: null;
}
$accounts = $db->query('SELECT id, name, email FROM accounts ORDER BY id DESC')->fetchAll();
$form = $submitted ?? $editing ?? ['name' => '', 'email' => ''];
?>
<!doctype html>
<html lang="nl">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Accounts</title></head>
<body>
<h1>Accounts</h1>
<p>Maak accounts aan, bekijk ze, wijzig ze of verwijder ze.</p>
<?php if ($error): ?><p><?= h($error) ?></p><?php endif; ?>
<h2><?= $editing ? 'Account wijzigen' : 'Account aanmaken' ?></h2>
<form method="post">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
    <input type="hidden" name="action" value="<?= $editing ? 'update' : 'create' ?>">
    <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
    <p><label>Naam <input name="name" maxlength="80" value="<?= h($form['name']) ?>" required></label>
    <label>E-mail <input name="email" type="email" value="<?= h($form['email']) ?>" required></label></p>
    <p><label><?= $editing ? 'Nieuw wachtwoord (optioneel)' : 'Wachtwoord' ?> <input name="password" type="password" <?= $editing ? '' : 'required' ?>></label></p>
    <button><?= $editing ? 'Opslaan' : 'Aanmaken' ?></button>
    <?php if ($editing): ?> <a href="index.php">Annuleren</a><?php endif; ?>
</form>
<h2>Accountlijst</h2>
<?php if (!$accounts): ?><p>Nog geen accounts.</p><?php else: ?>
<table><tr><th>Naam</th><th>E-mail</th><th>Acties</th></tr>
<?php foreach ($accounts as $account): ?>
<tr><td><?= h($account['name']) ?></td><td><?= h($account['email']) ?></td><td>
    <a href="?edit=<?= (int) $account['id'] ?>">Wijzigen</a>
    <form method="post" onsubmit="return confirm('Account verwijderen?')">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $account['id'] ?>">
        <button>Verwijderen</button>
    </form>
</td></tr>
<?php endforeach; ?></table>
<?php endif; ?>
</body>
</html>