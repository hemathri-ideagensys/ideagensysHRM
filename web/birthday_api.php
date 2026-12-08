<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../lib/confs/Conf.php';
$conf = new Conf();
$host = method_exists($conf, 'getDbHost') ? $conf->getDbHost() : '127.0.0.1';
$port = method_exists($conf, 'getDbPort') ? $conf->getDbPort() : '3306';
$db   = method_exists($conf, 'getDbName') ? $conf->getDbName() : 'ideagensyshrm';
$user = method_exists($conf, 'getDbUser') ? $conf->getDbUser() : 'root';
$pass = method_exists($conf, 'getDbPass') ? $conf->getDbPass() : '';

$pdo = new PDO(
    "mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pdo->exec("
    CREATE TABLE IF NOT EXISTS custom_birthday_wishes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        emp_number INT NOT NULL,
        wish_date DATE NOT NULL,
        author_name VARCHAR(150) NOT NULL,
        type ENUM('like', 'comment') NOT NULL,
        comment_text TEXT NULL,
        thread_owner VARCHAR(150) NULL DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )
");
try {
    $pdo->exec("ALTER TABLE custom_birthday_wishes ADD COLUMN thread_owner VARCHAR(150) NULL DEFAULT NULL");
} catch (Exception $e) {
}

$action = $_GET['action'] ?? 'list';
$today = date('Y-m-d');

if ($action === 'list') {
    $currentUser = trim($_GET['user'] ?? '');
    $stmt = $pdo->query("
        SELECT emp_number, emp_firstname, emp_lastname
        FROM hs_hr_employee
        WHERE termination_id IS NULL
          AND emp_birthday IS NOT NULL
          AND DATE_FORMAT(emp_birthday, '%m-%d') = DATE_FORMAT(CURDATE(), '%m-%d')
        ORDER BY emp_firstname ASC, emp_lastname ASC
    ");
    $birthdays = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $mine = [];
    $others = [];
    foreach ($birthdays as $b) {
        $fullName = trim($b['emp_firstname'] . ' ' . $b['emp_lastname']);
        if ($currentUser !== '' && strcasecmp($fullName, $currentUser) === 0) {
            $mine[] = $b;
        } else {
            $others[] = $b;
        }
    }
    $birthdays = array_merge($mine, $others);

    foreach ($birthdays as &$b) {
        $empNum = (int)$b['emp_number'];
        $bdayFullName = trim($b['emp_firstname'] . ' ' . $b['emp_lastname']);
        $isBirthdayPerson = ($currentUser !== '' && strcasecmp($bdayFullName, $currentUser) === 0);

        $likeStmt = $pdo->prepare("SELECT author_name FROM custom_birthday_wishes WHERE emp_number = ? AND wish_date = ? AND type = 'like' ORDER BY id ASC");
        $likeStmt->execute([$empNum, $today]);
        $likes = $likeStmt->fetchAll(PDO::FETCH_COLUMN);

        if ($isBirthdayPerson) {
            $cmtStmt = $pdo->prepare("SELECT id, author_name, comment_text, COALESCE(thread_owner, author_name) AS thread_owner, DATE_FORMAT(created_at, '%h:%i %p') AS time_str FROM custom_birthday_wishes WHERE emp_number = ? AND wish_date = ? AND type = 'comment' ORDER BY id ASC");
            $cmtStmt->execute([$empNum, $today]);
        } else {
            $cmtStmt = $pdo->prepare("SELECT id, author_name, comment_text, COALESCE(thread_owner, author_name) AS thread_owner, DATE_FORMAT(created_at, '%h:%i %p') AS time_str FROM custom_birthday_wishes WHERE emp_number = ? AND wish_date = ? AND type = 'comment' AND LOWER(COALESCE(thread_owner, author_name)) = LOWER(?) ORDER BY id ASC");
            $cmtStmt->execute([$empNum, $today, $currentUser]);
        }

        // Group messages into separate 1-on-1 chat boxes by thread_owner
        $chatsMap = [];
        foreach ($cmtStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $partner = $row['thread_owner'];
            if (!isset($chatsMap[$partner])) {
                $chatsMap[$partner] = ['partner' => $partner, 'messages' => []];
            }
            $chatsMap[$partner]['messages'][] = $row;
        }

        $b['likes'] = $likes;
        $b['likedByMe'] = in_array($currentUser, $likes, true);
        $b['chats'] = array_values($chatsMap);
        usort($b['chats'], function ($x, $y) {
            $lastX = end($x['messages'])['id'] ?? 0;
            $lastY = end($y['messages'])['id'] ?? 0;
            return $lastY <=> $lastX;
        });
    }
    echo json_encode(['birthdays' => $birthdays]);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$empNum = (int)($input['emp_number'] ?? 0);
$author = trim($input['author'] ?? 'Employee');

if ($action === 'like' && $empNum > 0) {
    $check = $pdo->prepare("SELECT id FROM custom_birthday_wishes WHERE emp_number = ? AND wish_date = ? AND author_name = ? AND type = 'like'");
    $check->execute([$empNum, $today, $author]);
    if ($row = $check->fetch()) {
        $pdo->prepare("DELETE FROM custom_birthday_wishes WHERE id = ?")->execute([$row['id']]);
    } else {
        $pdo->prepare("INSERT INTO custom_birthday_wishes (emp_number, wish_date, author_name, type) VALUES (?, ?, ?, 'like')")
            ->execute([$empNum, $today, $author]);
    }
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'comment' && $empNum > 0) {
    $text = trim($input['comment'] ?? '');
    $threadOwner = trim($input['thread_owner'] ?? $author);
    if ($text !== '' && $threadOwner !== '') {
        $pdo->prepare("INSERT INTO custom_birthday_wishes (emp_number, wish_date, author_name, type, comment_text, thread_owner) VALUES (?, ?, ?, 'comment', ?, ?)")
            ->execute([$empNum, $today, $author, $text, $threadOwner]);
    }
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'edit') {
    $id = (int)($input['id'] ?? 0);
    $text = trim($input['comment'] ?? '');
    if ($id > 0 && $text !== '') {
        $pdo->prepare("UPDATE custom_birthday_wishes SET comment_text = ? WHERE id = ? AND author_name = ? AND type = 'comment'")
            ->execute([$text, $id, $author]);
    }
    echo json_encode(['ok' => true]);
    exit;
}