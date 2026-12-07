<?php
declare(strict_types=1);

const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
const COMPONENTS = ['Whole Blood', 'RBC', 'Platelets', 'Plasma'];
const ROLES = ['donor', 'requester', 'staff', 'admin'];

$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$cookieSameSite = getenv('BLOODCONNECT_COOKIE_SAMESITE') ?: 'Lax';
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps || strtolower($cookieSameSite) === 'none',
    'samesite' => $cookieSameSite,
]);
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
$allowedOrigin = getenv('BLOODCONNECT_ALLOWED_ORIGIN');
if ($allowedOrigin && ($_SERVER['HTTP_ORIGIN'] ?? '') === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type, Accept, X-CSRF-Token');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Vary: Origin');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $value = json_decode($raw, true);
    if (!is_array($value)) {
        respond(['error' => 'Request body must be valid JSON.'], 400);
    }
    return $value;
}

function db(): PDO
{
    static $db = null;
    if ($db instanceof PDO) {
        return $db;
    }
    $configuredPath = getenv('BLOODCONNECT_DB_PATH');
    $dbPath = $configuredPath !== false && $configuredPath !== ''
        ? $configuredPath
        : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'bloodconnect.sqlite';
    $directory = dirname($dbPath);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the database directory.');
    }
    $db = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec((string) file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.sql'));
    require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'seed.php';
    return $db;
}

function currentUser(PDO $db): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $query = $db->prepare('SELECT id, name, email FROM users WHERE id = ?');
    $query->execute([(int) $_SESSION['user_id']]);
    $user = $query->fetch();
    if (!$user) {
        session_destroy();
        return null;
    }
    $roles = $db->prepare('SELECT role FROM user_roles WHERE user_id = ? ORDER BY CASE role WHEN "admin" THEN 1 WHEN "staff" THEN 2 WHEN "donor" THEN 3 ELSE 4 END');
    $roles->execute([(int) $user['id']]);
    $user['roles'] = array_column($roles->fetchAll(), 'role');
    $user['role'] = in_array($_SESSION['active_role'] ?? '', $user['roles'], true)
        ? $_SESSION['active_role']
        : ($user['roles'][0] ?? 'requester');
    $_SESSION['active_role'] = $user['role'];
    return $user;
}

function requireUser(PDO $db): array
{
    $user = currentUser($db);
    if (!$user) {
        respond(['error' => 'Sign in to continue.'], 401);
    }
    return $user;
}

function requireRole(PDO $db, array $roles): array
{
    $user = requireUser($db);
    if (!in_array($user['role'], $roles, true)) {
        respond(['error' => 'Your current role is not permitted to perform this action.'], 403);
    }
    return $user;
}

function value(array $data, string $key, int $maxLength = 180): string
{
    $item = trim((string) ($data[$key] ?? ''));
    if ($item === '' || strlen($item) > $maxLength) {
        respond(['error' => ucfirst(str_replace('_', ' ', $key)) . ' is required and must be under ' . $maxLength . ' characters.'], 422);
    }
    return $item;
}

function parseDate(mixed $value): ?DateTimeImmutable
{
    if (!is_string($value)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
        return null;
    }
    return $date;
}

function validGroup(mixed $group): string
{
    if (!is_string($group) || !in_array($group, BLOOD_GROUPS, true)) {
        respond(['error' => 'Choose a valid blood group.'], 422);
    }
    return $group;
}

function compatible(string $donor, string $recipient): bool
{
    $abo = static function (string $group): string {
        return substr($group, 0, -1);
    };
    $rhCompatible = str_ends_with($donor, '-') || str_ends_with($recipient, '+');
    $d = $abo($donor);
    $r = $abo($recipient);
    $aboCompatible = $d === 'O' || $d === $r || ($d === 'A' && $r === 'AB') || ($d === 'B' && $r === 'AB');
    return $aboCompatible && $rhCompatible;
}

function donorEligible(array $donor): bool
{
    if ((int) $donor['age'] < 18 || (int) $donor['age'] > 65) {
        return false;
    }
    if (!$donor['last_donation_at']) {
        return true;
    }
    return (new DateTimeImmutable($donor['last_donation_at']))->modify('+90 days') <= new DateTimeImmutable('today');
}

function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $earth = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

function safeUser(array $user): array
{
    return [
        'id' => (int) $user['id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'role' => $user['role'],
        'roles' => $user['roles'],
    ];
}

function addNotification(PDO $db, int $userId, string $title, string $message, string $type = 'info'): void
{
    $statement = $db->prepare('INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)');
    $statement->execute([$userId, $title, $message, $type]);
}

function authorizedContact(array $request, array $user): bool
{
    return in_array($user['role'], ['staff', 'admin'], true)
        || (int) $request['requester_id'] === (int) $user['id']
        || (!empty($request['accepted_by']) && (int) $request['accepted_by'] === (int) $user['id']);
}

function publicRequest(PDO $db, array $request, array $user): array
{
    $canSeeContact = authorizedContact($request, $user);
    $request['can_manage'] = in_array($user['role'], ['staff', 'admin'], true)
        || (int) $request['requester_id'] === (int) $user['id'];
    if (!$request['can_manage']) {
        unset($request['requester_name']);
    }
    $request['accepted_donor'] = null;
    $canSeeAcceptedDonor = !empty($request['accepted_by'])
        && (in_array($user['role'], ['staff', 'admin'], true) || (int) $request['requester_id'] === (int) $user['id']);
    if ($canSeeAcceptedDonor) {
        $accepted = $db->prepare(
            'SELECT u.name, d.phone, d.city, d.area FROM users u
             JOIN donor_profiles d ON d.user_id = u.id WHERE u.id = ?'
        );
        $accepted->execute([(int) $request['accepted_by']]);
        $donorContact = $accepted->fetch();
        if ($donorContact) {
            $request['accepted_donor'] = $donorContact;
        }
    }
    $request['my_response'] = null;
    if ($user['role'] === 'donor') {
        $response = $db->prepare('SELECT action FROM request_responses WHERE request_id = ? AND donor_id = ?');
        $response->execute([(int) $request['id'], (int) $user['id']]);
        $request['my_response'] = $response->fetchColumn() ?: null;
    }
    unset($request['requester_id'], $request['accepted_by']);
    $request['id'] = (int) $request['id'];
    $request['units'] = (int) $request['units'];
    $request['contact'] = $canSeeContact
        ? ['name' => $request['contact_name'], 'phone' => $request['contact_phone']]
        : null;
    unset($request['contact_name'], $request['contact_phone'], $request['latitude'], $request['longitude']);
    return $request;
}

try {
    $db = db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $route = trim((string) ($_GET['route'] ?? ''), '/');
    $data = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? body() : [];
    $user = currentUser($db);

    if ($method === 'GET' && $route === 'auth/csrf') {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        respond(['csrf_token' => $_SESSION['csrf_token']]);
    }

    if ($method === 'POST') {
        $providedToken = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '' || $providedToken === '' || !hash_equals($sessionToken, $providedToken)) {
            respond(['error' => 'Your security token expired. Refresh the page and try again.'], 419);
        }
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '') {
            $originHost = parse_url($origin, PHP_URL_HOST);
            $requestHost = $_SERVER['HTTP_HOST'] ?? '';
            $requestHost = strtolower(preg_replace('/:\d+$/', '', $requestHost));
            $allowedOrigin = getenv('BLOODCONNECT_ALLOWED_ORIGIN') ?: '';
            if ($allowedOrigin !== '' ? $origin !== $allowedOrigin : strtolower((string) $originHost) !== $requestHost) {
                respond(['error' => 'Request origin is not allowed.'], 403);
            }
        }
    }

    if ($method === 'GET' && $route === 'health') {
        respond(['ok' => true, 'database' => 'sqlite']);
    }

    if ($method === 'POST' && $route === 'auth/signup') {
        $name = value($data, 'name', 80);
        $email = filter_var(trim((string) ($data['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $password = (string) ($data['password'] ?? '');
        $role = (string) ($data['role'] ?? 'requester');
        if (!$email || strlen($password) < 8) {
            respond(['error' => 'Enter a valid email and a password of at least 8 characters.'], 422);
        }
        if (!in_array($role, ['donor', 'requester'], true)) {
            respond(['error' => 'Public registration is limited to donor and requester roles.'], 422);
        }
        $db->beginTransaction();
        try {
            $insert = $db->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
            $insert->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $userId = (int) $db->lastInsertId();
            $db->prepare('INSERT INTO user_roles (user_id, role) VALUES (?, ?)')->execute([$userId, $role]);
            if ($role === 'donor') {
                $age = filter_var($data['age'] ?? null, FILTER_VALIDATE_INT);
                $phone = value($data, 'phone', 24);
                $city = value($data, 'city', 100);
                $area = value($data, 'area', 100);
                if ($age === false || $age < 18 || $age > 65) {
                    respond(['error' => 'Donor age must be between 18 and 65.'], 422);
                }
                $group = validGroup($data['blood_group'] ?? null);
                $lat = isset($data['latitude'], $data['longitude']) ? (float) $data['latitude'] : null;
                $lng = isset($data['latitude'], $data['longitude']) ? (float) $data['longitude'] : null;
                if (($lat !== null && ($lat < -90 || $lat > 90)) || ($lng !== null && ($lng < -180 || $lng > 180))) {
                    respond(['error' => 'Location coordinates are invalid.'], 422);
                }
                $db->prepare(
                    'INSERT INTO donor_profiles (user_id, blood_group, age, city, area, latitude, longitude, phone) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$userId, $group, $age, $city, $area, $lat, $lng, $phone]);
            }
            $db->commit();
        } catch (PDOException $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (str_contains($error->getMessage(), 'UNIQUE')) {
                respond(['error' => 'An account with that email already exists.'], 409);
            }
            throw $error;
        }
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['user_id'] = $userId;
        $_SESSION['active_role'] = $role;
        respond(['user' => safeUser(currentUser($db) ?? [])], 201);
    }

    if ($method === 'POST' && $route === 'auth/login') {
        $now = time();
        $attempts = $_SESSION['login_attempts'] ?? ['count' => 0, 'started' => $now];
        if (($now - (int) ($attempts['started'] ?? $now)) > 900) {
            $attempts = ['count' => 0, 'started' => $now];
        }
        if ((int) ($attempts['count'] ?? 0) >= 8) {
            respond(['error' => 'Too many sign-in attempts. Wait 15 minutes and try again.'], 429);
        }
        $email = filter_var(trim((string) ($data['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $password = (string) ($data['password'] ?? '');
        $statement = $db->prepare('SELECT id, name, email, password_hash FROM users WHERE email = ?');
        $statement->execute([$email ?: '']);
        $account = $statement->fetch();
        if (!$account || !password_verify($password, $account['password_hash'])) {
            $attempts['count'] = (int) ($attempts['count'] ?? 0) + 1;
            $_SESSION['login_attempts'] = $attempts;
            respond(['error' => 'Email or password is incorrect.'], 401);
        }
        unset($_SESSION['login_attempts']);
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['user_id'] = (int) $account['id'];
        $currentUser = currentUser($db);
        respond(['user' => safeUser($currentUser ?? [])]);
    }

    if ($method === 'POST' && $route === 'auth/logout') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $route === 'auth/me') {
        respond(['user' => $user ? safeUser($user) : null]);
    }

    if ($method === 'POST' && $route === 'auth/switch-role') {
        $user = requireUser($db);
        $role = (string) ($data['role'] ?? '');
        if (!in_array($role, $user['roles'], true)) {
            respond(['error' => 'That role has not been granted to this account.'], 403);
        }
        $_SESSION['active_role'] = $role;
        $user['role'] = $role;
        respond(['user' => safeUser($user)]);
    }

    if ($method === 'POST' && $route === 'admin/grant-role') {
        requireRole($db, ['admin']);
        $email = filter_var(trim((string) ($data['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $role = (string) ($data['role'] ?? '');
        if (!$email || !in_array($role, ['requester', 'staff', 'admin'], true)) {
            respond(['error' => 'Provide a valid email and role.'], 422);
        }
        $account = $db->prepare('SELECT id FROM users WHERE email = ?');
        $account->execute([$email]);
        $targetId = $account->fetchColumn();
        if (!$targetId) {
            respond(['error' => 'No account exists for that email.'], 404);
        }
        $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role) VALUES (?, ?)')->execute([(int) $targetId, $role]);
        respond(['ok' => true, 'message' => 'Role granted.']);
    }

    if ($method === 'GET' && $route === 'dashboard') {
        $requests = $db->query(
            "SELECT r.*, u.name AS requester_name FROM blood_requests r JOIN users u ON u.id = r.requester_id
             WHERE r.status IN ('open', 'accepted') ORDER BY CASE r.urgency WHEN 'Critical' THEN 1 WHEN 'Urgent' THEN 2 ELSE 3 END, r.created_at DESC LIMIT 20"
        )->fetchAll();
        $inventory = $db->query(
            "SELECT blood_group, component, SUM(units) AS units,
             MIN(CASE WHEN units > 0 THEN expires_on END) AS next_expiry
             FROM inventory_batches WHERE expires_on >= date('now') GROUP BY blood_group, component ORDER BY blood_group, component"
        )->fetchAll();
        $camps = $db->query(
            "SELECT c.id, c.title, c.venue, c.city, c.area, c.latitude, c.longitude, c.camp_date, c.groups_needed, c.slots_total,
             u.name AS organizer, (SELECT COUNT(*) FROM camp_bookings b WHERE b.camp_id = c.id AND b.status != 'cancelled') AS booked
             FROM camps c JOIN users u ON u.id = c.organizer_id WHERE c.camp_date >= date('now') ORDER BY c.camp_date LIMIT 10"
        )->fetchAll();
        $donorCount = (int) $db->query('SELECT COUNT(*) FROM donor_profiles WHERE available = 1')->fetchColumn();
        $activeRequests = array_map(fn(array $r): array => publicRequest($db, $r, $user ?? ['id' => 0, 'role' => 'guest']), $requests);
        foreach ($camps as &$campItem) {
            $campItem['groups_needed'] = json_decode($campItem['groups_needed'], true) ?: [];
            $campItem['slots_total'] = (int) $campItem['slots_total'];
            $campItem['booked'] = (int) $campItem['booked'];
        }
        unset($campItem);
        $notifications = [];
        if ($user) {
            $query = $db->prepare('SELECT id, title, message, type, read_at, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 12');
            $query->execute([(int) $user['id']]);
            $notifications = $query->fetchAll();
        }
        respond([
            'user' => $user ? safeUser($user) : null,
            'stats' => [
                'available_donors' => $donorCount,
                'open_requests' => (int) $db->query("SELECT COUNT(*) FROM blood_requests WHERE status = 'open'")->fetchColumn(),
                'inventory_units' => (int) $db->query("SELECT COALESCE(SUM(units), 0) FROM inventory_batches WHERE expires_on >= date('now')")->fetchColumn(),
                'upcoming_camps' => count($camps),
            ],
            'requests' => $activeRequests,
            'inventory' => $inventory,
            'camps' => $camps,
            'notifications' => $notifications,
        ]);
    }

    if ($method === 'GET' && $route === 'requests') {
        $rows = $db->query(
            "SELECT r.*, u.name AS requester_name FROM blood_requests r JOIN users u ON u.id = r.requester_id
             WHERE r.status != 'cancelled' ORDER BY CASE r.urgency WHEN 'Critical' THEN 1 WHEN 'Urgent' THEN 2 ELSE 3 END, r.created_at DESC"
        )->fetchAll();
        $safe = array_map(fn(array $r): array => publicRequest($db, $r, $user ?? ['id' => 0, 'role' => 'guest']), $rows);
        respond(['requests' => $safe]);
    }

    if ($method === 'POST' && $route === 'requests') {
        $user = requireRole($db, ['requester', 'staff', 'admin']);
        $patient = value($data, 'patient', 120);
        $group = validGroup($data['blood_group'] ?? null);
        $units = filter_var($data['units'] ?? null, FILTER_VALIDATE_INT);
        $urgency = (string) ($data['urgency'] ?? 'Routine');
        if ($units === false || $units < 1 || $units > 20 || !in_array($urgency, ['Critical', 'Urgent', 'Routine'], true)) {
            respond(['error' => 'Choose 1–20 units and a valid urgency level.'], 422);
        }
        $hospital = value($data, 'hospital', 140);
        $city = value($data, 'city', 100);
        $area = value($data, 'area', 100);
        $contactName = value($data, 'contact_name', 80);
        $contactPhone = value($data, 'contact_phone', 24);
        $lat = isset($data['latitude'], $data['longitude']) ? (float) $data['latitude'] : null;
        $lng = isset($data['latitude'], $data['longitude']) ? (float) $data['longitude'] : null;
        if (($lat !== null && ($lat < -90 || $lat > 90)) || ($lng !== null && ($lng < -180 || $lng > 180))) {
            respond(['error' => 'Location coordinates are invalid.'], 422);
        }
        $insert = $db->prepare(
            'INSERT INTO blood_requests
             (requester_id, patient, blood_group, units, urgency, hospital, city, area, latitude, longitude, contact_name, contact_phone)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([(int) $user['id'], $patient, $group, $units, $urgency, $hospital, $city, $area, $lat, $lng, $contactName, $contactPhone]);
        $requestId = (int) $db->lastInsertId();
        if ($urgency === 'Critical') {
            $donors = $db->query('SELECT user_id, blood_group, age, last_donation_at, city FROM donor_profiles WHERE available = 1')->fetchAll();
            foreach ($donors as $donor) {
                if (!compatible($donor['blood_group'], $group) || !donorEligible($donor)) {
                    continue;
                }
                // Avoid broadcasting emergency alerts across unrelated cities. This is a city-level
                // notification filter, not a promise that a donor is nearby or available now.
                if (strcasecmp(trim((string) $donor['city']), $city) !== 0) {
                    continue;
                }
                addNotification($db, (int) $donor['user_id'], 'Critical blood request', $group . ' needed at ' . $hospital . ' in ' . $city . '. Accept to see contact details.', 'critical');
            }
        }
        respond(['id' => $requestId, 'message' => 'Request published. Donor contact details remain private until accepted.'], 201);
    }

    if ($method === 'POST' && $route === 'requests/respond') {
        $user = requireRole($db, ['donor']);
        $requestId = filter_var($data['request_id'] ?? null, FILTER_VALIDATE_INT);
        $action = (string) ($data['action'] ?? '');
        if (!$requestId || !in_array($action, ['accept', 'decline', 'fulfilled'], true)) {
            respond(['error' => 'Choose a valid request and action.'], 422);
        }
        $query = $db->prepare('SELECT * FROM blood_requests WHERE id = ?');
        $query->execute([$requestId]);
        $request = $query->fetch();
        if (!$request || $request['status'] !== 'open') {
            respond(['error' => 'This request is no longer open.'], 409);
        }
        $profile = $db->prepare('SELECT * FROM donor_profiles WHERE user_id = ?');
        $profile->execute([(int) $user['id']]);
        $donor = $profile->fetch();
        if (!$donor || !(bool) $donor['available'] || !donorEligible($donor)) {
            respond(['error' => 'Your donor profile is unavailable or not currently eligible.'], 403);
        }
        if ($action === 'fulfilled') {
            respond(['error' => 'Only the requester or blood bank staff can mark a request fulfilled.'], 403);
        }
        if ($action === 'accept' && !compatible($donor['blood_group'], $request['blood_group'])) {
            respond(['error' => 'Your blood group is not compatible with this request.'], 403);
        }
        if ($action === 'accept') {
            $db->beginTransaction();
            try {
                $update = $db->prepare("UPDATE blood_requests SET status = 'accepted', accepted_by = ? WHERE id = ? AND status = 'open'");
                $update->execute([(int) $user['id'], $requestId]);
                if ($update->rowCount() !== 1) {
                    $db->rollBack();
                    respond(['error' => 'Another donor has already accepted this request.'], 409);
                }
                $db->prepare('INSERT INTO request_responses (request_id, donor_id, action) VALUES (?, ?, ?)')->execute([$requestId, (int) $user['id'], $action]);
                $db->commit();
            } catch (PDOException $error) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                if (str_contains($error->getMessage(), 'UNIQUE')) {
                    respond(['error' => 'You already responded to this request.'], 409);
                }
                throw $error;
            }
            if ($update->rowCount() !== 1) {
                respond(['error' => 'Another donor has already accepted this request.'], 409);
            }
            addNotification($db, (int) $request['requester_id'], 'A donor accepted your request', $user['name'] . ' accepted request #' . $requestId . '. You can now coordinate directly.', 'success');
        } else {
            try {
                $db->prepare('INSERT INTO request_responses (request_id, donor_id, action) VALUES (?, ?, ?)')->execute([$requestId, (int) $user['id'], $action]);
            } catch (PDOException $error) {
                if (str_contains($error->getMessage(), 'UNIQUE')) {
                    respond(['error' => 'You already responded to this request.'], 409);
                }
                throw $error;
            }
        }
        respond([
            'ok' => true,
            'message' => $action === 'accept' ? 'Accepted. The requester contact is now available to you.' : 'Response saved.',
            'contact' => $action === 'accept' ? ['name' => $request['contact_name'], 'phone' => $request['contact_phone']] : null,
        ]);
    }

    if ($method === 'POST' && $route === 'requests/fulfill') {
        $user = requireUser($db);
        $requestId = filter_var($data['request_id'] ?? null, FILTER_VALIDATE_INT);
        $query = $db->prepare('SELECT requester_id, status FROM blood_requests WHERE id = ?');
        $query->execute([$requestId ?: 0]);
        $row = $query->fetch();
        if (!$row) {
            respond(['error' => 'Request not found.'], 404);
        }
        if (!in_array($user['role'], ['staff', 'admin'], true) && (int) $row['requester_id'] !== (int) $user['id']) {
            respond(['error' => 'Only the requester or staff can mark this fulfilled.'], 403);
        }
        $update = $db->prepare("UPDATE blood_requests SET status = 'fulfilled' WHERE id = ? AND status IN ('open', 'accepted')");
        $update->execute([$requestId]);
        if ($update->rowCount() !== 1) {
            respond(['error' => 'This request is already closed.'], 409);
        }
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $route === 'matches') {
        $user = requireRole($db, ['requester', 'staff', 'admin']);
        $requestId = filter_var($_GET['request_id'] ?? null, FILTER_VALIDATE_INT);
        $query = $db->prepare('SELECT * FROM blood_requests WHERE id = ?');
        $query->execute([$requestId ?: 0]);
        $request = $query->fetch();
        if (!$request) {
            respond(['error' => 'Request not found.'], 404);
        }
        if (!in_array($user['role'], ['staff', 'admin'], true) && (int) $request['requester_id'] !== (int) $user['id']) {
            respond(['error' => 'You can only view matches for your own request.'], 403);
        }
        $donorQuery = $db->prepare(
            'SELECT d.user_id, d.blood_group, d.city, d.area, d.latitude, d.longitude, d.age, d.last_donation_at
             FROM donor_profiles d WHERE d.available = 1
             AND NOT EXISTS (
               SELECT 1 FROM request_responses rr
               WHERE rr.request_id = ? AND rr.donor_id = d.user_id AND rr.action = "decline"
             )'
        );
        $donorQuery->execute([(int) $requestId]);
        $donors = $donorQuery->fetchAll();
        $matches = [];
        foreach ($donors as $donor) {
            if (!compatible($donor['blood_group'], $request['blood_group']) || !donorEligible($donor)) {
                continue;
            }
            $distance = null;
            if ($request['latitude'] !== null && $request['longitude'] !== null && $donor['latitude'] !== null && $donor['longitude'] !== null) {
                $distance = round(distanceKm((float) $request['latitude'], (float) $request['longitude'], (float) $donor['latitude'], (float) $donor['longitude']), 1);
            }
            $matches[] = [
                'id' => (int) $donor['user_id'],
                'name' => 'Eligible donor',
                'blood_group' => $donor['blood_group'],
                'city' => $donor['city'],
                'area' => $donor['area'],
                'distance_km' => $distance,
                'eligible' => true,
            ];
        }
        usort($matches, static fn(array $a, array $b): int => ($a['distance_km'] ?? PHP_INT_MAX) <=> ($b['distance_km'] ?? PHP_INT_MAX));
        respond(['matches' => $matches, 'request' => ['id' => (int) $request['id'], 'blood_group' => $request['blood_group']]]);
    }

    if ($method === 'GET' && $route === 'donor/profile') {
        $user = requireRole($db, ['donor']);
        $profile = $db->prepare(
            'SELECT blood_group, age, city, area, phone, available, last_donation_at FROM donor_profiles WHERE user_id = ?'
        );
        $profile->execute([(int) $user['id']]);
        $donor = $profile->fetch();
        if (!$donor) {
            respond(['error' => 'Complete your donor profile before continuing.'], 404);
        }
        $donor['eligible'] = donorEligible($donor);
        $donor['available'] = (bool) $donor['available'];
        $donor['history'] = $db->prepare('SELECT donated_at, donation_type, note FROM donation_history WHERE donor_id = ? ORDER BY donated_at DESC');
        $donor['history']->execute([(int) $user['id']]);
        $donor['history'] = $donor['history']->fetchAll();
        respond(['profile' => $donor]);
    }

    if ($method === 'POST' && $route === 'donor/availability') {
        $user = requireRole($db, ['donor']);
        $available = filter_var($data['available'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($available === null) {
            respond(['error' => 'Availability must be true or false.'], 422);
        }
        $profile = $db->prepare('SELECT * FROM donor_profiles WHERE user_id = ?');
        $profile->execute([(int) $user['id']]);
        $donor = $profile->fetch();
        if (!$donor) {
            respond(['error' => 'Donor profile not found.'], 404);
        }
        if ($available && !donorEligible($donor)) {
            respond(['error' => 'You are in the 90-day donation cooldown and cannot be marked available yet.'], 403);
        }
        $db->prepare('UPDATE donor_profiles SET available = ? WHERE user_id = ?')->execute([$available ? 1 : 0, (int) $user['id']]);
        respond(['available' => $available]);
    }

    if ($method === 'POST' && $route === 'donor/donation') {
        $user = requireRole($db, ['donor']);
        $profile = $db->prepare('SELECT * FROM donor_profiles WHERE user_id = ?');
        $profile->execute([(int) $user['id']]);
        $donor = $profile->fetch();
        if (!$donor || !donorEligible($donor)) {
            respond(['error' => 'Donation history cannot be updated until your 90-day cooldown is complete.'], 403);
        }
        $date = (string) ($data['donated_at'] ?? date('Y-m-d'));
        $dateObject = parseDate($date);
        if (!$dateObject || $dateObject > new DateTimeImmutable('today') || $dateObject < new DateTimeImmutable('-90 days')) {
            respond(['error' => 'Donation date must be within the last 90 days and cannot be in the future.'], 422);
        }
        $db->prepare('INSERT INTO donation_history (donor_id, donated_at, donation_type, note) VALUES (?, ?, ?, ?)')
            ->execute([(int) $user['id'], $date, 'Whole blood', trim((string) ($data['note'] ?? ''))]);
        $db->prepare('UPDATE donor_profiles SET last_donation_at = ?, available = 0 WHERE user_id = ?')
            ->execute([$date, (int) $user['id']]);
        respond(['ok' => true, 'eligible_after' => $dateObject->modify('+90 days')->format('Y-m-d')], 201);
    }

    if ($method === 'GET' && $route === 'inventory') {
        $expired = $db->query(
            "SELECT id, blood_group, component, units FROM inventory_batches WHERE units > 0 AND expires_on < date('now')"
        )->fetchAll();
        if ($expired) {
            $db->beginTransaction();
            foreach ($expired as $batch) {
                $db->prepare('UPDATE inventory_batches SET units = 0 WHERE id = ? AND units > 0')->execute([(int) $batch['id']]);
                $db->prepare('INSERT INTO inventory_audit (batch_id, action, blood_group, component, units, note) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([(int) $batch['id'], 'expired', $batch['blood_group'], $batch['component'], (int) $batch['units'], 'Expired batch removed from available stock']);
            }
            $db->commit();
        }
        $inventory = $db->query(
            "SELECT id, blood_group, component, units, expires_on, source,
             CAST(julianday(expires_on) - julianday('now') AS INTEGER) AS days_left
             FROM inventory_batches WHERE units > 0 AND expires_on >= date('now')
             ORDER BY expires_on, blood_group, component"
        )->fetchAll();
        foreach ($inventory as &$batch) {
            $batch['id'] = (int) $batch['id'];
            $batch['units'] = (int) $batch['units'];
            $batch['days_left'] = (int) $batch['days_left'];
        }
        unset($batch);
        $audit = $db->query(
            'SELECT a.batch_id, a.action, a.blood_group, a.component, a.units, a.note, a.created_at, u.name AS actor
             FROM inventory_audit a LEFT JOIN users u ON u.id = a.actor_id ORDER BY a.id DESC LIMIT 20'
        )->fetchAll();
        respond(['batches' => $inventory, 'audit' => $audit]);
    }

    if ($method === 'POST' && $route === 'inventory/add') {
        $user = requireRole($db, ['staff', 'admin']);
        $group = validGroup($data['blood_group'] ?? null);
        $component = (string) ($data['component'] ?? '');
        $units = filter_var($data['units'] ?? null, FILTER_VALIDATE_INT);
        $expiry = (string) ($data['expires_on'] ?? '');
        $source = value($data, 'source', 120);
        $expiryDate = parseDate($expiry);
        if (!in_array($component, COMPONENTS, true) || $units === false || $units < 1 || $units > 500 || !$expiryDate || $expiryDate <= new DateTimeImmutable('today')) {
            respond(['error' => 'Check component, 1–500 units, and a future expiry date.'], 422);
        }
        $db->prepare('INSERT INTO inventory_batches (blood_group, component, units, expires_on, source, created_by) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$group, $component, $units, $expiry, $source, (int) $user['id']]);
        $batchId = (int) $db->lastInsertId();
        $db->prepare('INSERT INTO inventory_audit (batch_id, action, blood_group, component, units, note, actor_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$batchId, 'received', $group, $component, $units, 'Stock received from ' . $source, (int) $user['id']]);
        respond(['ok' => true, 'batch_id' => $batchId], 201);
    }

    if ($method === 'POST' && $route === 'inventory/issue') {
        $user = requireRole($db, ['staff', 'admin']);
        $group = validGroup($data['blood_group'] ?? null);
        $component = (string) ($data['component'] ?? '');
        $units = filter_var($data['units'] ?? null, FILTER_VALIDATE_INT);
        $note = value($data, 'note', 160);
        if (!in_array($component, COMPONENTS, true) || $units === false || $units < 1 || $units > 500) {
            respond(['error' => 'Choose a valid component and issue quantity.'], 422);
        }
        $db->beginTransaction();
        $query = $db->prepare(
            "SELECT id, units FROM inventory_batches WHERE blood_group = ? AND component = ? AND units > 0 AND expires_on >= date('now') ORDER BY expires_on, id"
        );
        $query->execute([$group, $component]);
        $batches = $query->fetchAll();
        $availableUnits = array_sum(array_map(static fn(array $batch): int => (int) $batch['units'], $batches));
        if ($availableUnits < $units) {
            $db->rollBack();
            respond(['error' => 'Insufficient unexpired stock. Available: ' . $availableUnits . ' units.'], 409);
        }
        $remaining = $units;
        foreach ($batches as $batch) {
            if ($remaining === 0) {
                break;
            }
            $issue = min($remaining, (int) $batch['units']);
            $db->prepare('UPDATE inventory_batches SET units = units - ? WHERE id = ?')->execute([$issue, (int) $batch['id']]);
            $db->prepare('INSERT INTO inventory_audit (batch_id, action, blood_group, component, units, note, actor_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([(int) $batch['id'], 'issued', $group, $component, $issue, $note, (int) $user['id']]);
            $remaining -= $issue;
        }
        $db->commit();
        respond(['ok' => true, 'issued' => $units, 'strategy' => 'FEFO']);
    }

    if ($method === 'GET' && $route === 'camps') {
        $statement = $db->query(
            "SELECT c.id, c.title, c.venue, c.city, c.area, c.latitude, c.longitude, c.camp_date, c.groups_needed, c.slots_total,
             u.name AS organizer, (SELECT COUNT(*) FROM camp_bookings b WHERE b.camp_id = c.id AND b.status != 'cancelled') AS booked
             FROM camps c JOIN users u ON u.id = c.organizer_id WHERE c.camp_date >= date('now') ORDER BY c.camp_date"
        );
        $camps = $statement->fetchAll();
        foreach ($camps as &$campItem) {
            $campItem['id'] = (int) $campItem['id'];
            $campItem['slots_total'] = (int) $campItem['slots_total'];
            $campItem['booked'] = (int) $campItem['booked'];
            $campItem['groups_needed'] = json_decode($campItem['groups_needed'], true) ?: [];
        }
        unset($campItem);
        respond(['camps' => $camps]);
    }

    if ($method === 'POST' && $route === 'camps') {
        $user = requireRole($db, ['staff', 'admin']);
        $title = value($data, 'title', 120);
        $venue = value($data, 'venue', 160);
        $city = value($data, 'city', 100);
        $area = value($data, 'area', 100);
        $date = (string) ($data['camp_date'] ?? '');
        $dateObject = parseDate($date);
        $slots = filter_var($data['slots_total'] ?? null, FILTER_VALIDATE_INT);
        $groups = $data['groups_needed'] ?? [];
        if (!$dateObject || $dateObject < new DateTimeImmutable('today') || $slots === false || $slots < 1 || $slots > 1000 || !is_array($groups)) {
            respond(['error' => 'Provide a future camp date, 1–1000 slots, and valid blood groups.'], 422);
        }
        foreach ($groups as $group) {
            validGroup($group);
        }
        $lat = isset($data['latitude'], $data['longitude']) ? (float) $data['latitude'] : null;
        $lng = isset($data['latitude'], $data['longitude']) ? (float) $data['longitude'] : null;
        $db->prepare(
            'INSERT INTO camps (title, venue, city, area, latitude, longitude, camp_date, organizer_id, groups_needed, slots_total)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$title, $venue, $city, $area, $lat, $lng, $date, (int) $user['id'], json_encode(array_values(array_unique($groups)), JSON_THROW_ON_ERROR), $slots]);
        respond(['id' => (int) $db->lastInsertId()], 201);
    }

    if ($method === 'POST' && $route === 'camps/book') {
        $user = requireUser($db);
        $campId = filter_var($data['camp_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$campId) {
            respond(['error' => 'Choose a valid camp.'], 422);
        }
        $db->beginTransaction();
        $campQuery = $db->prepare('SELECT * FROM camps WHERE id = ? AND camp_date >= date("now")');
        $campQuery->execute([$campId]);
        $camp = $campQuery->fetch();
        if (!$camp) {
            $db->rollBack();
            respond(['error' => 'Camp not found or registration has closed.'], 404);
        }
        $bookedQuery = $db->prepare("SELECT COUNT(*) FROM camp_bookings WHERE camp_id = ? AND status != 'cancelled'");
        $bookedQuery->execute([$campId]);
        if ((int) $bookedQuery->fetchColumn() >= (int) $camp['slots_total']) {
            $db->rollBack();
            respond(['error' => 'This camp is fully booked.'], 409);
        }
        $passCode = 'BC-' . strtoupper(bin2hex(random_bytes(5)));
        try {
            $db->prepare('INSERT INTO camp_bookings (camp_id, user_id, pass_code) VALUES (?, ?, ?)')->execute([$campId, (int) $user['id'], $passCode]);
        } catch (PDOException $error) {
            $db->rollBack();
            if (str_contains($error->getMessage(), 'UNIQUE')) {
                respond(['error' => 'You are already registered for this camp.'], 409);
            }
            throw $error;
        }
        $db->commit();
        respond(['pass_code' => $passCode, 'camp' => ['title' => $camp['title'], 'venue' => $camp['venue'], 'camp_date' => $camp['camp_date']], 'attendee' => $user['name']], 201);
    }

    if ($method === 'POST' && $route === 'camps/verify') {
        requireRole($db, ['staff', 'admin']);
        $passCode = strtoupper(trim((string) ($data['pass_code'] ?? '')));
        $query = $db->prepare(
            "SELECT b.id, b.pass_code, b.status, u.name AS attendee, c.title, c.venue, c.camp_date
             FROM camp_bookings b JOIN users u ON u.id = b.user_id JOIN camps c ON c.id = b.camp_id
             WHERE b.pass_code = ?"
        );
        $query->execute([$passCode]);
        $booking = $query->fetch();
        if (!$booking) {
            respond(['error' => 'Pass not found.'], 404);
        }
        if ($booking['status'] === 'cancelled') {
            respond(['error' => 'This pass was cancelled.'], 409);
        }
        if ($booking['status'] === 'booked') {
            $db->prepare("UPDATE camp_bookings SET status = 'checked_in' WHERE id = ?")->execute([(int) $booking['id']]);
            $booking['status'] = 'checked_in';
        }
        respond(['pass' => $booking]);
    }

    if ($method === 'GET' && $route === 'notifications') {
        $user = requireUser($db);
        $query = $db->prepare('SELECT id, title, message, type, read_at, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 50');
        $query->execute([(int) $user['id']]);
        respond(['notifications' => $query->fetchAll()]);
    }

    if ($method === 'POST' && $route === 'notifications/read') {
        $user = requireUser($db);
        $notificationId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$notificationId) {
            respond(['error' => 'Choose a valid notification.'], 422);
        }
        $db->prepare('UPDATE notifications SET read_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?')
            ->execute([$notificationId, (int) $user['id']]);
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $route === 'map') {
        // Only show facilities/camps entered and verified by authorized staff. Never display hard-coded demo hospitals.
        $campRows = $db->query(
            "SELECT title AS name, 'Donation camp' AS kind, city, area, latitude, longitude FROM camps WHERE camp_date >= date('now') AND latitude IS NOT NULL"
        )->fetchAll();
        $locations = $campRows;
        $requestedGroup = $_GET['blood_group'] ?? null;
        if ($requestedGroup !== null && $requestedGroup !== '') {
            $user = requireRole($db, ['requester', 'staff', 'admin']);
            $group = validGroup($requestedGroup);
            $donorRows = $db->query(
                'SELECT d.blood_group, d.city, d.area, d.latitude, d.longitude, d.age, d.last_donation_at
                 FROM donor_profiles d WHERE d.available = 1 AND d.latitude IS NOT NULL AND d.longitude IS NOT NULL'
            )->fetchAll();
            $areas = [];
            foreach ($donorRows as $donor) {
                if (!compatible($donor['blood_group'], $group) || !donorEligible($donor)) {
                    continue;
                }
                $mapLat = round((float) $donor['latitude'], 1);
                $mapLng = round((float) $donor['longitude'], 1);
                $key = $donor['city'] . '|' . $mapLat . '|' . $mapLng;
                if (!isset($areas[$key])) {
                    $areas[$key] = [
                        'name' => 'Potential donor area',
                        'kind' => 'Matching donor area',
                        'city' => $donor['city'],
                        'area' => 'Nearby area',
                        'latitude_total' => 0.0,
                        'longitude_total' => 0.0,
                        'count' => 0,
                    ];
                }
                $areas[$key]['latitude_total'] += (float) $donor['latitude'];
                $areas[$key]['longitude_total'] += (float) $donor['longitude'];
                $areas[$key]['count']++;
            }
            foreach ($areas as $area) {
                $count = $area['count'];
                $locations[] = [
                    'name' => $area['name'],
                    'kind' => $area['kind'],
                    'city' => $area['city'],
                    'area' => $area['area'],
                    'latitude' => round($area['latitude_total'] / $count, 1),
                    'longitude' => round($area['longitude_total'] / $count, 1),
                    'matching_donors' => $count,
                ];
            }
        }
        respond(['locations' => $locations, 'provider' => 'OpenStreetMap']);
    }

    respond(['error' => 'Endpoint not found.'], 404);
} catch (Throwable $error) {
    error_log('[BloodConnect API] ' . $error->getMessage());
    respond(['error' => 'The server could not complete this request. Please try again.'], 500);
}
