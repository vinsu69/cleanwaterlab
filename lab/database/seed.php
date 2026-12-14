<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../bootstrap.php';

try {
    $pdo = db();
    $pdo->beginTransaction();

    $pdo->exec("INSERT INTO roles (role_name) VALUES ('analyst'), ('reviewer'), ('admin')
        ON DUPLICATE KEY UPDATE role_name = VALUES(role_name)");
    $roleIds = $pdo->query('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);

    $accounts = [
        ['Lab Analyst One', 'admin@gmail.com', '12345678', 'admin', 'AN-01'],
        ['Lab Analyst Two', 'analyst2@lab.local', 'Analyst123!', 'analyst', 'AN-02'],
        ['Lab Analyst Three', 'analyst3@lab.local', 'Analyst123!', 'analyst', 'AN-03'],
        ['Lab Reviewer', 'reviewer@lab.local', 'Reviewer123!', 'reviewer', null],
    ];
    $findUser = $pdo->prepare('SELECT user_id FROM users WHERE email = ?');
    $addUser = $pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role_id) VALUES (?, ?, ?, ?)'
    );
    $updateAdminRole = $pdo->prepare('UPDATE users SET role_id = ? WHERE user_id = ?');
    $addAnalyst = $pdo->prepare(
        'INSERT INTO analysts (analyst_code, user_id) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)'
    );
    $userIds = [];
    foreach ($accounts as [$fullName, $email, $password, $role, $analystCode]) {
        $findUser->execute([$email]);
        $userId = $findUser->fetchColumn();
        if (!$userId) {
            $addUser->execute([$fullName, $email, password_hash($password, PASSWORD_DEFAULT), $roleIds[$role]]);
            $userId = (int) $pdo->lastInsertId();
        } elseif ($email === 'admin@gmail.com') {
            $updateAdminRole->execute([$roleIds[$role], $userId]);
        }
        $userIds[$analystCode ?? $email] = (int) $userId;
        if ($analystCode) {
            $addAnalyst->execute([$analystCode, $userId]);
        }
    }

    $clients = [
        ['CL-01', 'AquaFarm'],
        ['CL-02', 'Green Village'],
        ['CL-03', 'Town Clinic'],
    ];
    $addClient = $pdo->prepare(
        'INSERT INTO clients (client_id, client_name) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE client_name = VALUES(client_name)'
    );
    foreach ($clients as $client) {
        $addClient->execute($client);
    }

    $parameters = [
        ['pH', 'pH'],
        ['Turbidity', 'NTU'],
        ['Residual chlorine', 'mg/L'],
    ];
    $addParameter = $pdo->prepare(
        'INSERT INTO test_parameters (parameter_name, standard_unit) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE standard_unit = VALUES(standard_unit)'
    );
    foreach ($parameters as $parameter) {
        $addParameter->execute($parameter);
    }
    $parameterIds = $pdo->query(
        'SELECT parameter_name, parameter_id FROM test_parameters'
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    $samples = [
        ['SMP-01', 'CL-01', '2026-09-01', 'Well A', '2026-09-02', [
            ['pH', 'AN-01', 7.2, '2026-09-03', true],
            ['Turbidity', 'AN-02', 1.8, '2026-09-03', true],
        ]],
        ['SMP-02', 'CL-02', '2026-09-03', 'Tap B', '2026-09-04', [
            ['pH', 'AN-01', 6.8, '2026-09-05', true],
            ['Residual chlorine', 'AN-03', 0.3, '2026-09-05', false],
        ]],
        ['SMP-03', 'CL-01', '2026-09-07', 'Well C', '2026-09-08', [
            ['Turbidity', 'AN-02', 2.4, '2026-09-09', true],
        ]],
        ['SMP-04', 'CL-03', '2026-09-09', 'Tap C', '2026-09-10', [
            ['pH', 'AN-01', 7.0, '2026-09-11', false],
            ['Turbidity', 'AN-02', 0.9, '2026-09-11', false],
        ]],
        ['SMP-05', 'CL-02', '2026-09-12', 'Well B', '2026-09-13', [
            ['Residual chlorine', 'AN-03', null, null, false],
        ]],
        ['SMP-06', 'CL-03', '2026-09-14', 'Tap D', '2026-09-15', [
            ['pH', 'AN-01', null, null, false],
        ]],
    ];
    $addSample = $pdo->prepare(
        'INSERT INTO samples (sample_code, client_id, collection_date, source_location, received_date)
         VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE client_id = VALUES(client_id)'
    );
    $addTest = $pdo->prepare(
        'INSERT INTO sample_tests
         (sample_code, parameter_id, analyst_code, result_value, test_date, verification_status, verified_by, verified_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE analyst_code = VALUES(analyst_code)'
    );
    foreach ($samples as [$code, $client, $collected, $source, $received, $tests]) {
        $addSample->execute([$code, $client, $collected, $source, $received]);
        foreach ($tests as [$parameter, $analyst, $value, $date, $verified]) {
            $addTest->execute([
                $code,
                $parameterIds[$parameter],
                $analyst,
                $value,
                $date,
                $verified ? 'Verified' : 'Pending',
                $verified ? $userIds['reviewer@lab.local'] : null,
                $verified ? $date . ' 12:00:00' : null,
            ]);
        }
    }

    $pdo->commit();
    echo "Demo data is ready.\n";
    echo "Admin: admin@gmail.com / 12345678\n";
    echo "Reviewer: reviewer@lab.local / Reviewer123!\n";
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Seeding failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
