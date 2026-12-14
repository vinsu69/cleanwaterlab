<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function valid_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

$page = $_GET['page'] ?? (current_user() ? 'dashboard' : 'login');
$allowedPages = ['login', 'register', 'dashboard', 'samples', 'sample', 'report'];
if (!in_array($page, $allowedPages, true)) {
    http_response_code(404);
    $page = 'login';
}

try {
    $pdo = db();
    if ($sessionUser = current_user()) {
        $statement = $pdo->prepare(
            'SELECT u.user_id, u.full_name, u.email, r.role_name AS role, a.analyst_code
             FROM users u
             JOIN roles r ON r.role_id = u.role_id
             LEFT JOIN analysts a ON a.user_id = u.user_id
             WHERE u.user_id = ?'
        );
        $statement->execute([$sessionUser['user_id']]);
        $freshUser = $statement->fetch();
        if ($freshUser) {
            $_SESSION['user'] = $freshUser;
        } else {
            unset($_SESSION['user']);
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $action = $_POST['action'] ?? '';

        if ($action === 'login') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');
            $statement = $pdo->prepare(
                'SELECT u.user_id, u.full_name, u.email, u.password_hash, r.role_name AS role, a.analyst_code
                 FROM users u
                 JOIN roles r ON r.role_id = u.role_id
                 LEFT JOIN analysts a ON a.user_id = u.user_id
                 WHERE u.email = ?'
            );
            $statement->execute([$email]);
            $user = $statement->fetch();
            if ($user && password_verify($password, $user['password_hash'])) {
                session_regenerate_id(true);
                unset($user['password_hash']);
                $_SESSION['user'] = $user;
                redirect('dashboard');
            }
            flash('That email and password combination was not recognized.', 'error');
            redirect('login');
        }

        if ($action === 'register') {
            $name = trim((string) ($_POST['full_name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');
            if ($name === '' || mb_strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || strlen($password) < 10) {
                flash('Enter your name, a valid email, and a password of at least 10 characters.', 'error');
                redirect('register');
            }
            $statement = $pdo->prepare('SELECT 1 FROM users WHERE email = ?');
            $statement->execute([$email]);
            if ($statement->fetchColumn()) {
                flash('An account already uses that email. Sign in or use a different address.', 'error');
                redirect('register');
            }

            $pdo->beginTransaction();
            $roleId = $pdo->query("SELECT role_id FROM roles WHERE role_name = 'reviewer'")->fetchColumn();
            if (!$roleId) {
                throw new RuntimeException('The reviewer role is missing. Import database/schema.sql first.');
            }
            $statement = $pdo->prepare(
                'INSERT INTO users (full_name, email, password_hash, role_id) VALUES (?, ?, ?, ?)'
            );
            $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $roleId]);
            $userId = (int) $pdo->lastInsertId();
            $pdo->commit();

            session_regenerate_id(true);
            $_SESSION['user'] = [
                'user_id' => $userId,
                'full_name' => $name,
                'email' => $email,
                'role' => 'reviewer',
            ];
            flash('Your reviewer account is ready.');
            redirect('dashboard');
        }

        if ($action === 'logout') {
            require_login();
            $_SESSION = [];
            session_regenerate_id(true);
            flash('You have been signed out.');
            redirect('login');
        }

        if ($action === 'add_sample') {
            $user = require_analyst_access();
            $code = strtoupper(trim((string) ($_POST['sample_code'] ?? '')));
            $clientId = trim((string) ($_POST['client_id'] ?? ''));
            $collected = (string) ($_POST['collection_date'] ?? '');
            $received = (string) ($_POST['received_date'] ?? '');
            $source = trim((string) ($_POST['source_location'] ?? ''));
            $selected = $_POST['parameters'] ?? [];
            $assigned = $_POST['analysts'] ?? [];

            if (!preg_match('/^[A-Z0-9-]{3,30}$/', $code)
                || !valid_date($collected) || !valid_date($received)
                || $received < $collected || $source === '' || mb_strlen($source) > 160
                || !is_array($selected) || count($selected) === 0 || count($selected) > 20
                || !is_array($assigned)) {
                flash('Check the sample code, dates, source, and selected test parameters.', 'error');
                redirect('samples');
            }

            $statement = $pdo->prepare('SELECT 1 FROM samples WHERE sample_code = ?');
            $statement->execute([$code]);
            if ($statement->fetchColumn()) {
                flash('That sample code is already in use. Enter a unique sample code.', 'error');
                redirect('samples');
            }
            $statement = $pdo->prepare('SELECT 1 FROM clients WHERE client_id = ?');
            $statement->execute([$clientId]);
            if (!$statement->fetchColumn()) {
                flash('Choose a client from the list before registering the sample.', 'error');
                redirect('samples');
            }

            $parameterIds = array_values(array_unique(array_map('intval', $selected)));
            $placeholders = implode(',', array_fill(0, count($parameterIds), '?'));
            $statement = $pdo->prepare(
                "SELECT COUNT(*) FROM test_parameters WHERE parameter_id IN ({$placeholders})"
            );
            $statement->execute($parameterIds);
            if ((int) $statement->fetchColumn() !== count($parameterIds)) {
                flash('One or more selected test parameters are no longer available.', 'error');
                redirect('samples');
            }
            $statement = $pdo->prepare('SELECT 1 FROM analysts WHERE analyst_code = ?');
            foreach ($parameterIds as $parameterId) {
                $analystCode = (string) ($assigned[$parameterId] ?? '');
                $statement->execute([$analystCode]);
                if (!$statement->fetchColumn()) {
                    flash('Choose a valid analyst for every selected test.', 'error');
                    redirect('samples');
                }
            }

            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                'INSERT INTO samples (sample_code, client_id, collection_date, source_location, received_date)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $statement->execute([$code, $clientId, $collected, $source, $received]);
            $statement = $pdo->prepare(
                'INSERT INTO sample_tests (sample_code, parameter_id, analyst_code) VALUES (?, ?, ?)'
            );
            foreach ($parameterIds as $parameterId) {
                $analystCode = (string) ($assigned[$parameterId] ?? '');
                $statement->execute([$code, $parameterId, $analystCode]);
            }
            $pdo->commit();
            flash("Sample {$code} has been registered.");
            redirect('sample&id=' . rawurlencode($code));
        }

        if ($action === 'save_result') {
            $user = require_analyst_access();
            $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT);
            $result = trim((string) ($_POST['result_value'] ?? ''));
            $testDate = trim((string) ($_POST['test_date'] ?? ''));
            if (!$assignmentId || ($result !== '' && !preg_match('/^-?\d{1,8}(?:\.\d{1,4})?$/', $result))
                || ($testDate !== '' && !valid_date($testDate))) {
                flash('Enter a numeric result and a valid test date.', 'error');
                redirect('sample&id=' . rawurlencode((string) ($_POST['sample_code'] ?? '')));
            }
            $statement = $pdo->prepare(
                'UPDATE sample_tests SET result_value = ?, test_date = ?
                 WHERE assignment_id = ? AND analyst_code = ? AND verification_status = \'Pending\''
            );
            $statement->execute([
                $result === '' ? null : $result,
                $testDate === '' ? null : $testDate,
                $assignmentId,
                $user['analyst_code'],
            ]);
            if ($statement->rowCount() !== 1) {
                flash('This test is not assigned to you, or it has already been verified.', 'error');
            } else {
                flash('Test result saved. A reviewer must verify it before it can appear in a report.');
            }
            redirect('sample&id=' . rawurlencode((string) ($_POST['sample_code'] ?? '')));
        }

        if ($action === 'verify_result') {
            $user = require_role('reviewer');
            $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT);
            $sampleCode = (string) ($_POST['sample_code'] ?? '');
            $statement = $pdo->prepare(
                "UPDATE sample_tests
                 SET verification_status = 'Verified', verified_by = ?, verified_at = NOW()
                 WHERE assignment_id = ? AND verification_status = 'Pending'
                   AND result_value IS NOT NULL AND test_date IS NOT NULL"
            );
            $statement->execute([$user['user_id'], $assignmentId]);
            if ($statement->rowCount() !== 1) {
                flash('A result and test date are required, or this result was already verified.', 'error');
            } else {
                flash('Result verified and added to the sample report.');
            }
            redirect('sample&id=' . rawurlencode($sampleCode));
        }

        if ($action === 'set_test_status') {
            $user = require_role('admin');
            $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT);
            $sampleCode = trim((string) ($_POST['sample_code'] ?? ''));
            $status = $_POST['verification_status'] ?? '';
            if (!$assignmentId || $sampleCode === '' || !in_array($status, ['Pending', 'Verified'], true)) {
                flash('Choose a valid sample test and status.', 'error');
                redirect('samples');
            }

            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                'SELECT assignment_id FROM sample_tests
                 WHERE assignment_id = ? AND sample_code = ? FOR UPDATE'
            );
            $statement->execute([$assignmentId, $sampleCode]);
            if ($statement->fetchColumn() === false) {
                $pdo->rollBack();
                flash('The selected sample test could not be found.', 'error');
                redirect('sample&id=' . rawurlencode($sampleCode));
            }

            $statement = $pdo->prepare('CALL sp_set_test_status(?, ?, ?, ?)');
            $statement->execute([$assignmentId, $sampleCode, $status, $user['user_id']]);
            $statement->closeCursor();
            $pdo->commit();
            flash("Test status changed to {$status}.");
            redirect('sample&id=' . rawurlencode($sampleCode));
        }

        if ($action === 'set_sample_status') {
            $user = require_role('admin');
            $sampleCode = trim((string) ($_POST['sample_code'] ?? ''));
            $status = $_POST['verification_status'] ?? '';
            if ($sampleCode === '' || !in_array($status, ['Pending', 'Verified'], true)) {
                flash('Choose a valid sample and status.', 'error');
                redirect('samples');
            }

            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                'SELECT assignment_id, verification_status
                 FROM sample_tests WHERE sample_code = ? FOR UPDATE'
            );
            $statement->execute([$sampleCode]);
            $sampleTests = $statement->fetchAll();
            if (!$sampleTests) {
                $pdo->rollBack();
                flash('This sample has no assigned tests to update.', 'error');
                redirect('samples');
            }

            $statement = $pdo->prepare('CALL sp_set_sample_status(?, ?, ?)');
            $statement->execute([$sampleCode, $status, $user['user_id']]);
            $statement->closeCursor();

            $pdo->commit();
            flash("Sample {$sampleCode} status changed to {$status}.");
            redirect('samples');
        }

        http_response_code(400);
        exit('Unknown form action.');
    }

    $user = current_user();
    if ($user && in_array($page, ['login', 'register'], true)) {
        redirect('dashboard');
    }
    if (!$user && !in_array($page, ['login', 'register'], true)) {
        redirect('login');
    }

    $flashMessage = take_flash();
    $clients = [];
    $parameters = [];
    $analysts = [];
    $samples = [];
    $sample = null;
    $tests = [];
    $statusHistory = [];
    $reportReady = false;
    $stats = [];

    if ($user) {
        if ($page === 'samples') {
            $search = trim((string) ($_GET['q'] ?? ''));
            $statement = $pdo->prepare(
                'SELECT s.sample_code, s.collection_date, s.source_location, s.received_date,
                        c.client_name,
                        COUNT(st.assignment_id) AS test_count,
                        SUM(st.verification_status = \'Verified\') AS verified_count
                 FROM samples s
                 JOIN clients c ON c.client_id = s.client_id
                 LEFT JOIN sample_tests st ON st.sample_code = s.sample_code
                 WHERE (? = \'\' OR s.sample_code LIKE ? OR c.client_name LIKE ? OR s.source_location LIKE ?)
                 GROUP BY s.sample_code
                 ORDER BY s.received_date DESC, s.sample_code'
            );
            $like = '%' . $search . '%';
            $statement->execute([$search, $like, $like, $like]);
            $samples = $statement->fetchAll();

            if (in_array($user['role'], ['analyst', 'admin'], true)) {
                $clients = $pdo->query('SELECT client_id, client_name FROM clients ORDER BY client_name')->fetchAll();
                $parameters = $pdo->query(
                    'SELECT parameter_id, parameter_name, standard_unit FROM test_parameters ORDER BY parameter_name'
                )->fetchAll();
                $analysts = $pdo->query(
                    'SELECT a.analyst_code, u.full_name FROM analysts a
                     JOIN users u ON u.user_id = a.user_id ORDER BY u.full_name'
                )->fetchAll();
            }
        } elseif ($page === 'sample' || $page === 'report') {
            $sampleCode = trim((string) ($_GET['id'] ?? ''));
            $statement = $pdo->prepare(
                'SELECT s.*, c.client_name FROM samples s JOIN clients c ON c.client_id = s.client_id
                 WHERE s.sample_code = ?'
            );
            $statement->execute([$sampleCode]);
            $sample = $statement->fetch();
            if (!$sample) {
                http_response_code(404);
                exit('Sample not found.');
            }
            $statement = $pdo->prepare(
                'SELECT st.assignment_id, st.result_value, st.test_date, st.verification_status,
                        st.analyst_code, st.verified_at, p.parameter_name, p.standard_unit,
                        analyst.full_name AS analyst_name, reviewer.full_name AS reviewer_name
                 FROM sample_tests st
                 JOIN test_parameters p ON p.parameter_id = st.parameter_id
                 JOIN analysts a ON a.analyst_code = st.analyst_code
                 JOIN users analyst ON analyst.user_id = a.user_id
                 LEFT JOIN users reviewer ON reviewer.user_id = st.verified_by
                 WHERE st.sample_code = ? ORDER BY p.parameter_name'
            );
            $statement->execute([$sampleCode]);
            $tests = $statement->fetchAll();
            if ($page === 'sample' && $user['role'] === 'reviewer') {
                $statement = $pdo->prepare(
                    'SELECT history.previous_status, history.new_status, history.changed_at,
                            p.parameter_name, actor.full_name AS changed_by_name
                     FROM sample_test_status_history history
                     JOIN sample_tests st ON st.assignment_id = history.assignment_id
                     JOIN test_parameters p ON p.parameter_id = st.parameter_id
                     JOIN users actor ON actor.user_id = history.changed_by
                     WHERE st.sample_code = ?
                     ORDER BY history.changed_at DESC, history.history_id DESC'
                );
                $statement->execute([$sampleCode]);
                $statusHistory = $statement->fetchAll();
            }
            $statement = $pdo->prepare('SELECT fn_sample_report_ready(?)');
            $statement->execute([$sampleCode]);
            $reportReady = (bool) $statement->fetchColumn();
            if ($page === 'report' && !$reportReady) {
                http_response_code(403);
                exit('The final report is unavailable until every assigned test has been verified.');
            }
        } elseif ($page === 'dashboard') {
            $stats['samples'] = (int) $pdo->query('SELECT COUNT(*) FROM samples')->fetchColumn();
            $stats['pending'] = (int) $pdo->query(
                "SELECT COUNT(*) FROM sample_tests WHERE verification_status = 'Pending'"
            )->fetchColumn();
            $stats['verified'] = (int) $pdo->query(
                "SELECT COUNT(*) FROM sample_tests WHERE verification_status = 'Verified'"
            )->fetchColumn();
            if (in_array($user['role'], ['analyst', 'admin'], true)) {
                $statement = $pdo->prepare(
                    "SELECT COUNT(*) FROM sample_tests
                     WHERE analyst_code = ? AND verification_status = 'Pending'"
                );
                $statement->execute([$user['analyst_code']]);
                $stats['my_pending'] = (int) $statement->fetchColumn();
            }
            $statement = $pdo->query(
                'SELECT s.sample_code, c.client_name, s.source_location, s.received_date,
                        SUM(st.verification_status = \'Pending\') AS pending_count,
                        COUNT(st.assignment_id) AS test_count
                 FROM samples s JOIN clients c ON c.client_id = s.client_id
                 LEFT JOIN sample_tests st ON st.sample_code = s.sample_code
                 GROUP BY s.sample_code ORDER BY s.received_date DESC LIMIT 6'
            );
            $samples = $statement->fetchAll();
        }
    }
} catch (InvalidArgumentException $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash($error->getMessage(), 'error');
    redirect('samples');
} catch (PDOException $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($error->getMessage());
    http_response_code(500);
    $databaseError = true;
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($error->getMessage());
    http_response_code(500);
    $databaseError = true;
}

function status_class(string $status): string
{
    return $status === 'Verified' ? 'status status-verified' : 'status status-pending';
}

$databaseError = $databaseError ?? false;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(ucwords(str_replace('-', ' ', $page))) ?> · ClearWater Lab</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body class="<?= $user ? 'app-body' : 'auth-body' ?>">
<?php if ($databaseError): ?>
    <main class="setup-message">
        <div class="brand-mark">CW</div>
        <p class="eyebrow">DATABASE REQUEST</p>
        <h1>The database request could not be completed.</h1>
        <p>Confirm MySQL is running, import <code>database/schema.sql</code>, and check the database settings in <code>bootstrap.php</code>. Details are recorded in the PHP error log.</p>
    </main>
<?php elseif (!$user): ?>
    <main class="auth-layout">
        <section class="auth-story">
            <a class="brand" href="index.php"><span class="brand-mark">CW</span><span>ClearWater <small>LAB SYSTEM</small></span></a>
            <div class="story-copy">
                <p class="eyebrow">ENVIRONMENTAL WATER TESTING</p>
                <h1>Every sample.<br><em>Every result.</em><br>Accounted for.</h1>
                <p>Keep client samples, analyst assignments, and verified test results connected from intake to final report.</p>
            </div>
            <div class="story-footer"><span class="story-dot"></span> Sample integrity starts with a clear record.</div>
        </section>
        <section class="auth-panel">
            <div class="auth-card">
                <div class="mobile-brand"><span class="brand-mark">CW</span> ClearWater Lab</div>
                <p class="eyebrow"><?= $page === 'register' ? 'JOIN YOUR LAB' : 'LABORATORY WORKSPACE' ?></p>
                <h2><?= $page === 'register' ? 'Create your account' : 'Welcome back' ?></h2>
                <p class="muted"><?= $page === 'register' ? 'Create a reviewer account to verify completed test results.' : 'Sign in to continue to your sample workspace.' ?></p>
                <?php if ($flashMessage): ?><div class="notice notice-<?= e($flashMessage['kind']) ?>"><?= e($flashMessage['message']) ?></div><?php endif; ?>
                <form method="post" class="form-stack">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="<?= $page === 'register' ? 'register' : 'login' ?>">
                    <?php if ($page === 'register'): ?>
                        <label>Full name<input name="full_name" autocomplete="name" maxlength="120" required></label>
                    <?php endif; ?>
                    <label>Email address<input name="email" type="email" autocomplete="email" required></label>
                    <label>Password<input name="password" type="password" autocomplete="<?= $page === 'register' ? 'new-password' : 'current-password' ?>" minlength="<?= $page === 'register' ? '10' : '1' ?>" required></label>
                    <?php if ($page === 'register'): ?><p class="field-hint">All accounts created here receive the Reviewer role.</p><?php endif; ?>
                    <button class="button button-primary button-wide" type="submit"><?= $page === 'register' ? 'Create reviewer account' : 'Sign in to workspace' ?><span>→</span></button>
                </form>
                <p class="auth-switch"><?= $page === 'register' ? 'Already have an account?' : 'Need reviewer access?' ?> <a href="index.php?page=<?= $page === 'register' ? 'login' : 'register' ?>"><?= $page === 'register' ? 'Sign in' : 'Create a reviewer account' ?></a></p>
            </div>
        </section>
    </main>
<?php else: ?>
    <aside class="sidebar">
        <a class="brand" href="index.php?page=dashboard"><span class="brand-mark">CW</span><span>ClearWater <small>LAB SYSTEM</small></span></a>
        <div class="nav-caption">WORKSPACE</div>
        <nav class="main-nav">
            <a class="<?= $page === 'dashboard' ? 'active' : '' ?>" href="index.php?page=dashboard"><span class="nav-icon">⌂</span> Overview</a>
            <a class="<?= in_array($page, ['samples', 'sample', 'report'], true) ? 'active' : '' ?>" href="index.php?page=samples"><span class="nav-icon">◫</span> Samples <span class="nav-count"><?= (int) ($stats['samples'] ?? 0) ?: '' ?></span></a>
        </nav>
        <div class="sidebar-bottom">
            <div class="sidebar-note"><span class="note-icon">✳</span><div><strong>Result integrity</strong><small>Only verified results appear in final reports.</small></div></div>
            <div class="user-card"><div class="avatar"><?= e(strtoupper(substr($user['full_name'], 0, 1))) ?></div><div class="user-meta"><strong><?= e($user['full_name']) ?></strong><small><?= e(ucfirst($user['role'])) ?></small></div><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="logout"><button class="signout" type="submit" title="Sign out">↗</button></form></div>
        </div>
    </aside>
    <main class="main-content">
        <header class="topbar">
            <div><p class="eyebrow">CLEARWATER LAB <span>/</span> <?= e(strtoupper(str_replace('-', ' ', $page))) ?></p><h1><?= $page === 'dashboard' ? 'Good work starts with clarity.' : ($page === 'samples' ? 'Sample register' : ($page === 'report' ? 'Verified test report' : ($page === 'sample' ? 'Sample record' : 'Laboratory workspace'))) ?></h1></div>
            <div class="topbar-right"><span class="today"><?= e(date('D, M j, Y')) ?></span><span class="role-chip"><?= e(ucfirst($user['role'])) ?> workspace</span></div>
        </header>
        <?php if ($flashMessage): ?><div class="notice notice-<?= e($flashMessage['kind']) ?>"><?= e($flashMessage['message']) ?></div><?php endif; ?>

        <?php if ($page === 'dashboard'): ?>
            <section class="welcome-strip">
                <div><span class="eyebrow light-eyebrow"><?= $user['role'] === 'reviewer' ? 'REVIEW QUEUE' : 'ANALYST DESK' ?></span><h2><?= $user['role'] === 'reviewer' ? 'Protect the integrity of every result.' : 'Your samples, all in one place.' ?></h2><p><?= $user['role'] === 'reviewer' ? 'Review completed analyses and verify results before they are released.' : 'Track incoming water samples and keep assigned test work moving.' ?></p></div>
                <?php if (in_array($user['role'], ['analyst', 'admin'], true)): ?><a class="button button-light" href="index.php?page=samples#register-sample">Register a sample <span>＋</span></a><?php else: ?><a class="button button-light" href="index.php?page=samples">Review samples <span>→</span></a><?php endif; ?>
                <div class="watermark">✳</div>
            </section>
            <section class="stat-grid">
                <article class="stat-card"><div class="stat-label">SAMPLES IN LAB <span class="stat-icon mint">◫</span></div><strong><?= (int) $stats['samples'] ?></strong><small>Registered sample records</small></article>
                <article class="stat-card"><div class="stat-label"><?= $user['role'] === 'reviewer' ? 'AWAITING REVIEW' : 'MY TESTS PENDING' ?> <span class="stat-icon gold">◷</span></div><strong><?= (int) ($user['role'] === 'reviewer' ? $stats['pending'] : $stats['my_pending']) ?></strong><small><?= $user['role'] === 'reviewer' ? 'Results waiting for verification' : 'Assigned tests not yet verified' ?></small></article>
                <article class="stat-card"><div class="stat-label">VERIFIED RESULTS <span class="stat-icon blue">✓</span></div><strong><?= (int) $stats['verified'] ?></strong><small>Approved for sample reports</small></article>
            </section>
            <section class="content-card">
                <div class="section-heading"><div><p class="eyebrow">LATEST ACTIVITY</p><h2>Recent samples</h2></div><a class="text-link" href="index.php?page=samples">View all samples <span>→</span></a></div>
                <?= render_sample_table($samples, $user['role'] === 'admin') ?>
            </section>
        <?php elseif ($page === 'samples'): ?>
            <?php if (in_array($user['role'], ['analyst', 'admin'], true)): ?>
                <section class="content-card register-card" id="register-sample">
                    <div class="section-heading"><div><p class="eyebrow">SAMPLE INTAKE</p><h2>Register a new sample</h2><p class="muted">Add a sample and assign each required test to an analyst.</p></div><span class="section-mark">＋</span></div>
                    <?php if (!$clients || !$parameters || !$analysts): ?>
                        <div class="notice notice-error">Sample intake needs at least one client, test parameter, and analyst. Add them to the database first.</div>
                    <?php else: ?>
                    <form method="post" class="sample-form">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_sample">
                        <label>Sample code<input name="sample_code" placeholder="SMP-07" maxlength="30" required></label>
                        <label>Client<select name="client_id" required><option value="">Choose a client</option><?php foreach ($clients as $client): ?><option value="<?= e($client['client_id']) ?>"><?= e($client['client_name']) ?> · <?= e($client['client_id']) ?></option><?php endforeach; ?></select></label>
                        <label>Source location<input name="source_location" placeholder="Well A" maxlength="160" required></label>
                        <label>Collection date<input name="collection_date" type="date" required></label>
                        <label>Received date<input name="received_date" type="date" required></label>
                        <fieldset class="parameter-picker"><legend>Required tests <span>Choose an analyst for each</span></legend>
                            <?php foreach ($parameters as $parameter): ?><label class="parameter-row"><span><input type="checkbox" name="parameters[]" value="<?= (int) $parameter['parameter_id'] ?>" checked><strong><?= e($parameter['parameter_name']) ?></strong><small><?= e($parameter['standard_unit']) ?></small></span><select name="analysts[<?= (int) $parameter['parameter_id'] ?>]" aria-label="Analyst for <?= e($parameter['parameter_name']) ?>"><?php foreach ($analysts as $analyst): ?><option value="<?= e($analyst['analyst_code']) ?>" <?= $analyst['analyst_code'] === ($user['analyst_code'] ?? '') ? 'selected' : '' ?>><?= e($analyst['full_name']) ?></option><?php endforeach; ?></select></label><?php endforeach; ?>
                        </fieldset>
                        <div class="form-actions"><span class="field-hint">Results are entered after sample intake.</span><button class="button button-primary" type="submit">Save sample <span>→</span></button></div>
                    </form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <section class="content-card">
                <div class="section-heading"><div><p class="eyebrow">LAB REGISTER</p><h2>All samples <span class="count-pill"><?= count($samples) ?></span></h2></div><form class="search-form" method="get"><input type="hidden" name="page" value="samples"><input name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Search samples or clients"><button type="submit" aria-label="Search">⌕</button></form></div>
                <?= render_sample_table($samples, $user['role'] === 'admin') ?>
            </section>
        <?php elseif ($page === 'sample' || $page === 'report'): ?>
            <?php if ($page === 'sample'): ?>
                <a class="back-link" href="index.php?page=samples">← Back to sample register</a>
                <section class="sample-summary">
                    <div class="summary-main"><span class="eyebrow">SAMPLE RECORD</span><h2><?= e($sample['sample_code']) ?></h2><p><?= e($sample['client_name']) ?> <span>·</span> <?= e($sample['source_location']) ?></p></div>
                    <div class="summary-date"><small>COLLECTED</small><strong><?= e($sample['collection_date']) ?></strong></div><div class="summary-date"><small>RECEIVED</small><strong><?= e($sample['received_date']) ?></strong></div>
                    <div class="summary-action"><?php if ($reportReady): ?><a class="button button-primary" href="index.php?page=report&id=<?= rawurlencode($sample['sample_code']) ?>">View final report <span>→</span></a><?php else: ?><span class="muted small">Report unlocks when every test is verified.</span><?php endif; ?></div>
                </section>
                <section class="content-card">
                    <div class="section-heading"><div><p class="eyebrow">TEST WORKFLOW</p><h2>Assigned test results</h2></div><span class="count-pill"><?= count($tests) ?> tests</span></div>
                    <div class="table-wrap"><table><thead><tr><th>TEST PARAMETER</th><th>ANALYST</th><th>RESULT</th><th>TEST DATE</th><th>STATUS</th><th><?= in_array($user['role'], ['reviewer', 'admin'], true) ? 'REVIEW' : 'ACTION' ?></th></tr></thead><tbody>
                    <?php foreach ($tests as $test): ?><tr><td><strong><?= e($test['parameter_name']) ?></strong><small class="table-sub"><?= e($test['standard_unit']) ?></small></td><td><?= e($test['analyst_name']) ?></td><td><?= $test['result_value'] === null ? '<span class="muted">Not entered</span>' : e($test['result_value']) . ' <span class="muted">' . e($test['standard_unit']) . '</span>' ?></td><td><?= e($test['test_date'] ?? '—') ?></td><td><span class="<?= status_class($test['verification_status']) ?>"><?= e($test['verification_status']) ?></span></td><td class="action-cell">
                        <?php if ($user['role'] === 'admin'): ?>
                            <form method="post" class="status-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="set_test_status"><input type="hidden" name="assignment_id" value="<?= (int) $test['assignment_id'] ?>"><input type="hidden" name="sample_code" value="<?= e($sample['sample_code']) ?>"><select name="verification_status" aria-label="Status for <?= e($test['parameter_name']) ?>"><option value="Pending" <?= $test['verification_status'] === 'Pending' ? 'selected' : '' ?>>Pending</option><option value="Verified" <?= $test['verification_status'] === 'Verified' ? 'selected' : '' ?>>Verified</option></select><button class="button button-small" type="submit">Update</button></form>
                        <?php endif; ?>
                        <?php if (in_array($user['role'], ['analyst', 'admin'], true) && $test['analyst_code'] === ($user['analyst_code'] ?? '') && $test['verification_status'] === 'Pending'): ?>
                            <form method="post" class="inline-result"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_result"><input type="hidden" name="assignment_id" value="<?= (int) $test['assignment_id'] ?>"><input type="hidden" name="sample_code" value="<?= e($sample['sample_code']) ?>"><input name="result_value" type="number" step="0.0001" value="<?= e($test['result_value'] ?? '') ?>" placeholder="Value" aria-label="Result value"><input name="test_date" type="date" value="<?= e($test['test_date'] ?? '') ?>" aria-label="Test date"><button class="button button-small" type="submit">Save</button></form>
                        <?php elseif ($user['role'] === 'reviewer' && $test['verification_status'] === 'Pending' && $test['result_value'] !== null && $test['test_date'] !== null): ?>
                            <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="verify_result"><input type="hidden" name="assignment_id" value="<?= (int) $test['assignment_id'] ?>"><input type="hidden" name="sample_code" value="<?= e($sample['sample_code']) ?>"><button class="button button-small button-verify" type="submit">Verify result</button></form>
                        <?php elseif ($user['role'] === 'admin'): ?><span class="muted small">Status managed above</span>
                        <?php elseif ($test['verification_status'] === 'Verified'): ?><span class="muted small">Verified by <?= e($test['reviewer_name'] ?? 'reviewer') ?></span>
                        <?php else: ?><span class="muted small"><?= $user['role'] === 'analyst' ? 'Assigned analyst only' : 'Awaiting analyst result' ?></span><?php endif; ?>
                    </td></tr><?php endforeach; ?>
                    </tbody></table></div>
                    <div class="integrity-note"><span>✳</span><p><strong>Verification gate</strong> — Unverified results are for internal review only and are excluded from final reports.</p></div>
                </section>
                <?php if ($user['role'] === 'reviewer'): ?>
                    <section class="content-card">
                        <div class="section-heading"><div><p class="eyebrow">ADMIN ACTIVITY</p><h2>Status change history</h2></div></div>
                        <?php if ($statusHistory): ?>
                            <div class="table-wrap"><table><thead><tr><th>TEST</th><th>CHANGE</th><th>CHANGED BY</th><th>WHEN</th></tr></thead><tbody>
                            <?php foreach ($statusHistory as $change): ?><tr><td><?= e($change['parameter_name']) ?></td><td><?= e($change['previous_status']) ?> → <?= e($change['new_status']) ?></td><td><?= e($change['changed_by_name']) ?> (Admin)</td><td><?= e($change['changed_at']) ?></td></tr><?php endforeach; ?>
                            </tbody></table></div>
                        <?php else: ?>
                            <p class="muted small">No Admin status changes have been recorded for this sample.</p>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            <?php else: ?>
                <a class="back-link" href="index.php?page=sample&id=<?= rawurlencode($sample['sample_code']) ?>">← Back to sample</a>
                <section class="report-paper">
                    <div class="report-heading"><span class="brand-mark">CW</span><div><p class="eyebrow">ENVIRONMENTAL WATER-TESTING LABORATORY</p><h2>Water Sample Test Report</h2></div><span class="status status-verified">VERIFIED</span></div>
                    <div class="report-meta"><div><small>REPORT SAMPLE</small><strong><?= e($sample['sample_code']) ?></strong></div><div><small>CLIENT</small><strong><?= e($sample['client_name']) ?></strong></div><div><small>SOURCE LOCATION</small><strong><?= e($sample['source_location']) ?></strong></div><div><small>COLLECTED / RECEIVED</small><strong><?= e($sample['collection_date']) ?> / <?= e($sample['received_date']) ?></strong></div></div>
                    <h3>Verified test results</h3>
                    <div class="table-wrap"><table><thead><tr><th>PARAMETER</th><th>RESULT</th><th>UNIT</th><th>TEST DATE</th><th>ANALYST</th><th>VERIFIED BY</th></tr></thead><tbody><?php foreach ($tests as $test): ?><tr><td><strong><?= e($test['parameter_name']) ?></strong></td><td><?= e($test['result_value']) ?></td><td><?= e($test['standard_unit']) ?></td><td><?= e($test['test_date']) ?></td><td><?= e($test['analyst_name']) ?></td><td><?= e($test['reviewer_name'] ?? '—') ?></td></tr><?php endforeach; ?></tbody></table></div>
                    <p class="report-footnote">All results shown above have been verified by an authorized reviewer. This prototype report is for demonstration purposes.</p>
                    <button class="button button-primary print-button" onclick="window.print()" type="button">Print report <span>⤓</span></button>
                </section>
            <?php endif; ?>
        <?php endif; ?>
        <footer class="page-footer"><span>ClearWater Lab <span class="footer-dot">·</span> Sample tracking &amp; test results</span><span>Prototype · 2026</span></footer>
    </main>
<?php endif; ?>
</body>
</html>

<?php
function render_sample_table(array $samples, bool $isAdmin = false): void
{
    if (!$samples) {
        echo '<div class="empty-state"><span>◫</span><strong>No samples found</strong><p>Try a different search or register a new sample.</p></div>';
        return;
    }
    echo '<div class="table-wrap"><table><thead><tr><th>SAMPLE CODE</th><th>CLIENT</th><th>SOURCE</th><th>RECEIVED</th><th>TEST PROGRESS</th><th></th></tr></thead><tbody>';
    foreach ($samples as $row) {
        $total = (int) ($row['test_count'] ?? 0);
        $verified = (int) ($row['verified_count'] ?? 0);
        $pending = (int) ($row['pending_count'] ?? max(0, $total - $verified));
        $status = $total > 0 && $verified === $total ? 'Verified' : 'Pending';
        echo '<tr><td><a class="sample-link" href="index.php?page=sample&amp;id=' . rawurlencode((string) $row['sample_code']) . '">' . e($row['sample_code']) . '</a></td>';
        echo '<td>' . e($row['client_name']) . '</td><td>' . e($row['source_location']) . '</td><td>' . e($row['received_date']) . '</td>';
        echo '<td><span class="' . status_class($status) . '">' . e($status) . '</span> <small class="table-sub">' . $verified . ' / ' . $total . ' verified</small>';
        if ($isAdmin && $total > 0) {
            echo '<form method="post" class="sample-status-form"><input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="set_sample_status"><input type="hidden" name="sample_code" value="' . e($row['sample_code']) . '"><select name="verification_status" aria-label="Status for sample ' . e($row['sample_code']) . '"><option value="Pending"' . ($status === 'Pending' ? ' selected' : '') . '>Pending</option><option value="Verified"' . ($status === 'Verified' ? ' selected' : '') . '>Verified</option></select><button class="button button-small" type="submit">Update</button></form>';
        }
        echo '</td>';
        echo '<td><a class="row-arrow" href="index.php?page=sample&amp;id=' . rawurlencode((string) $row['sample_code']) . '" aria-label="Open sample">→</a></td></tr>';
    }
    echo '</tbody></table></div>';
}
?>
