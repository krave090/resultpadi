<?php
error_reporting(E_ALL); ini_set('display_errors','1');
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';

$VERSION_TAG = 'v2 · PostgreSQL/Neon';

// Mirror the connection logic in config/db.php so we can diagnose it here
$eff_host = getenv('DB_HOST') ?: 'ep-rapid-night-b9s7pray-pooler.c-7.eu-central-1.aws.neon.tech';
$eff_port = getenv('DB_PORT') ?: '5432';
$eff_user = getenv('DB_USER') ?: 'neondb_owner';
$eff_name = getenv('DB_NAME') ?: 'neondb';
$pass_set = (getenv('DB_PASS') !== false && getenv('DB_PASS') !== '');

// TCP reachability probe (network path only, no auth)
$tcp_ok = false; $tcp_msg = '';
$fp = @fsockopen($eff_host, (int)$eff_port, $errno, $errstr, 8);
if ($fp) { $tcp_ok = true; fclose($fp); } else { $tcp_msg = "($errno) $errstr"; }

function rp_pg_connect(): PDO {
    $host = getenv('DB_HOST') ?: 'ep-rapid-night-b9s7pray-pooler.c-7.eu-central-1.aws.neon.tech';
    $port = getenv('DB_PORT') ?: '5432';
    $user = getenv('DB_USER') ?: 'neondb_owner';
    $pass = getenv('DB_PASS') ?: '';
    $name = getenv('DB_NAME') ?: 'neondb';
    $dsn  = "pgsql:host={$host};port={$port};dbname={$name};sslmode=require";
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 45,
    ]);
}

$messages = []; $error = ''; $done = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = null; $lastErr = '';
    // Retry to survive Neon "wake from sleep" cold starts
    for ($try = 1; $try <= 3; $try++) {
        try { $pdo = rp_pg_connect(); $pdo->query('SELECT 1'); break; }
        catch (PDOException $e) { $lastErr = $e->getMessage(); $pdo = null; sleep(3); }
    }

    if (!$pdo) {
        if (stripos($lastErr, 'could not find driver') !== false) {
            $error = 'PHP on this host does NOT have the PostgreSQL driver (pdo_pgsql) enabled. Ask ZevCloud to enable it, or switch hosts.';
        } elseif (stripos($lastErr, 'timeout') !== false || stripos($lastErr, 'refused') !== false || stripos($lastErr, 'not known') !== false) {
            $error = 'Network cannot reach the Neon host. Check the Diagnostics panel below — if TCP is RED, your host is blocking outbound port 5432.';
        } elseif (stripos($lastErr, 'password') !== false || stripos($lastErr, 'auth') !== false) {
            $error = 'Reached Neon but authentication failed. The DB_PASS environment variable is likely NOT set on ZevCloud. Set it in your host env vars.';
        } else {
            $error = 'Connection failed after 3 tries. Last error: ' . $lastErr;
        }
    } else {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS super_admins (
                id SERIAL PRIMARY KEY, email VARCHAR(150) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS schools (
                id SERIAL PRIMARY KEY, school_name VARCHAR(180) NOT NULL, slug VARCHAR(180) NOT NULL UNIQUE,
                logo_url VARCHAR(255) DEFAULT NULL, admin_email VARCHAR(150) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
                termly_fee_paid_until DATE DEFAULT NULL, pin_price DECIMAL(10,2) DEFAULT 1000.00,
                settings_json TEXT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS classes (
                id SERIAL PRIMARY KEY, school_id INT NOT NULL REFERENCES schools(id) ON DELETE CASCADE,
                name VARCHAR(50) NOT NULL, UNIQUE (school_id, name))");
            $pdo->exec("CREATE TABLE IF NOT EXISTS students (
                id SERIAL PRIMARY KEY, school_id INT NOT NULL REFERENCES schools(id) ON DELETE CASCADE,
                admission_no VARCHAR(60) NOT NULL, surname VARCHAR(80) NOT NULL, first_name VARCHAR(80) NOT NULL,
                class_name VARCHAR(50) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (school_id, admission_no))");
            $pdo->exec("CREATE TABLE IF NOT EXISTS teachers (
                id SERIAL PRIMARY KEY, school_id INT NOT NULL REFERENCES schools(id) ON DELETE CASCADE,
                name VARCHAR(100) NOT NULL, email VARCHAR(150) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
                class_assigned VARCHAR(50) NOT NULL, subject_assigned VARCHAR(100) NOT NULL,
                magic_token VARCHAR(64) DEFAULT NULL, token_expires_at TIMESTAMP DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS teacher_scores (
                id SERIAL PRIMARY KEY, school_id INT NOT NULL, student_id INT NOT NULL REFERENCES students(id) ON DELETE CASCADE,
                teacher_id INT NOT NULL REFERENCES teachers(id) ON DELETE CASCADE, subject VARCHAR(100) NOT NULL,
                session VARCHAR(20) NOT NULL, term VARCHAR(20) NOT NULL, ca_json TEXT NOT NULL,
                exam DECIMAL(6,2) NOT NULL, total DECIMAL(6,2) NOT NULL, remark VARCHAR(255) DEFAULT NULL,
                UNIQUE (student_id, subject, session, term))");
            $pdo->exec("CREATE TABLE IF NOT EXISTS results (
                id SERIAL PRIMARY KEY, student_id INT NOT NULL REFERENCES students(id) ON DELETE CASCADE,
                school_id INT NOT NULL REFERENCES schools(id) ON DELETE CASCADE, session VARCHAR(20) NOT NULL,
                term VARCHAR(20) NOT NULL, subjects_json TEXT NOT NULL, total_score DECIMAL(8,2) NOT NULL DEFAULT 0,
                average DECIMAL(6,2) NOT NULL DEFAULT 0, position INT DEFAULT NULL, teacher_remark TEXT DEFAULT NULL,
                affective_json TEXT DEFAULT NULL, psychomotor_json TEXT DEFAULT NULL, views INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS pins (
                id SERIAL PRIMARY KEY, pin_code VARCHAR(20) NOT NULL UNIQUE, is_used SMALLINT DEFAULT 0,
                used_at TIMESTAMP DEFAULT NULL, student_id INT DEFAULT NULL, result_id INT DEFAULT NULL,
                parent_id INT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS parents (
                id SERIAL PRIMARY KEY, email VARCHAR(150) UNIQUE NOT NULL, password_hash VARCHAR(255) NOT NULL,
                name VARCHAR(100) NOT NULL, phone VARCHAR(20) DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS parent_students (
                id SERIAL PRIMARY KEY, parent_id INT REFERENCES parents(id) ON DELETE CASCADE,
                student_id INT REFERENCES students(id) ON DELETE CASCADE, UNIQUE (parent_id, student_id))");
            $messages[] = "All 10 tables created/verified on Neon (PostgreSQL).";

            $check = $pdo->prepare("SELECT COUNT(*) FROM super_admins WHERE email=?");
            $check->execute(['admin@resultpadi.com']);
            if ((int)$check->fetchColumn() === 0) {
                $hash = password_hash('password123', PASSWORD_DEFAULT);
                $pdo->prepare("INSERT INTO super_admins (email, password_hash) VALUES (?,?)")
                    ->execute(['admin@resultpadi.com', $hash]);
                $messages[] = "Super Admin seeded: admin@resultpadi.com / password123";
            } else {
                $messages[] = "Super Admin already exists (left untouched).";
            }
            $done = true;
        } catch (PDOException $e) { $error = 'SQL error: ' . $e->getMessage(); }
    }
}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Install ResultPadi</title><script src="https://cdn.tailwindcss.com"></script>
<script>tailwind.config={theme:{extend:{colors:{royal:{50:'#eff6ff',100:'#dbeafe',200:'#bfdbfe',300:'#93c5fd',400:'#60a5fa',500:'#3b82f6',600:'#2563eb',700:'#1d4ed8',800:'#1e40af',900:'#1e3a8a',950:'#172554'}}}}}</script>
</head><body class="min-h-screen bg-slate-50 flex items-center justify-center p-4">
<div class="max-w-2xl w-full bg-white rounded-2xl shadow-xl border border-slate-200 p-8">
<div class="flex items-center justify-between mb-1">
<h1 class="text-2xl font-extrabold text-royal-900">Install ResultPadi</h1>
<span class="text-[10px] font-bold uppercase tracking-wider bg-royal-100 text-royal-700 px-2 py-1 rounded"><?= e($VERSION_TAG) ?></span>
</div>
<p class="text-sm text-slate-500 mb-5">Creates all tables on Neon and seeds the Super Admin.</p>

<!-- DIAGNOSTICS -->
<div class="mb-5 rounded-lg border border-slate-200 bg-slate-50 p-4 text-xs space-y-1 font-mono">
<p class="text-slate-500 font-sans font-bold mb-1">Network Diagnostics</p>
<p>Host: <span class="text-royal-800"><?= e($eff_host) ?></span></p>
<p>Port: <span class="text-royal-800"><?= e($eff_port) ?></span> &nbsp;|&nbsp; User: <span class="text-royal-800"><?= e($eff_user) ?></span> &nbsp;|&nbsp; DB: <span class="text-royal-800"><?= e($eff_name) ?></span></p>
<p>DB_PASS env: <span class="<?= $pass_set?'text-green-600':'text-red-600' ?>"><?= $pass_set?'SET':'NOT SET' ?></span></p>
<p>TCP reachability:
<?php if ($tcp_ok): ?><span class="text-green-600 font-bold">OK ✔ (port <?= e($eff_port) ?> reachable)</span>
<?php else: ?><span class="text-red-600 font-bold">FAILED ✘ <?= e($tcp_msg) ?></span><?php endif; ?>
</p>
</div>

<?php if ($error): ?>
<div class="mb-4 rounded-lg border border-red-300 bg-red-50 text-red-800 text-sm px-4 py-3"><strong>Error:</strong> <?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($done): ?>
<div class="mb-4 rounded-lg border border-green-300 bg-green-50 text-green-800 text-sm px-4 py-3"><strong>Installation complete! 🎉</strong></div>
<ul class="text-sm text-slate-700 space-y-1 mb-6">
<?php foreach ($messages as $m): ?><li class="flex items-start gap-2"><span class="text-green-600 font-bold">&#10003;</span><span><?= htmlspecialchars($m) ?></span></li><?php endforeach; ?>
</ul>
<div class="rounded-lg bg-slate-50 border border-slate-200 p-4 text-sm space-y-1">
<p><strong>Super Admin:</strong> admin@resultpadi.com / password123</p>
<p><strong>Parent portal:</strong> <a class="text-royal-700 underline" href="<?= htmlspecialchars(url('index.php')) ?>"><?= htmlspecialchars(url('index.php')) ?></a></p>
<p><strong>School admin:</strong> <a class="text-royal-700 underline" href="<?= htmlspecialchars(url('admin/login.php')) ?>"><?= htmlspecialchars(url('admin/login.php')) ?></a></p>
</div>
<div class="mt-5 text-center"><a href="<?= htmlspecialchars(url('index.php')) ?>" class="inline-block rounded-lg bg-royal-800 hover:bg-royal-900 text-white font-bold px-6 py-3 text-sm">Go to Homepage</a></div>
<p class="text-xs text-slate-400 mt-4 text-center">For security, delete <strong>install.php</strong> after installation.</p>
<?php else: ?>
<form method="post"><button type="submit" class="w-full rounded-lg bg-orange-500 hover:bg-orange-600 text-white font-bold py-3 text-sm">Run Installation</button></form>
<?php endif; ?>
</div></body></html>
