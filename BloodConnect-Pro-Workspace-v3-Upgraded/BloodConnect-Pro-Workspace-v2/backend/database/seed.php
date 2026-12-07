<?php
declare(strict_types=1);

// Demo accounts and sample records are disabled unless explicitly enabled for local testing.
if (getenv('BLOODCONNECT_DEMO_MODE') !== '1' || (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
    return;
}

$demoPassword = password_hash('demo1234', PASSWORD_DEFAULT);
$users = [
    ['Asha Donor', 'donor@bloodconnect.test', 'donor'],
    ['Mira Requester', 'requester@bloodconnect.test', 'requester'],
    ['City Blood Bank', 'staff@bloodconnect.test', 'staff'],
    ['BloodConnect Admin', 'admin@bloodconnect.test', 'admin'],
];
$userIds = [];
$insertUser = $db->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
$insertRole = $db->prepare('INSERT INTO user_roles (user_id, role) VALUES (?, ?)');
foreach ($users as [$name, $email, $role]) {
    $insertUser->execute([$name, $email, $demoPassword]);
    $userId = (int) $db->lastInsertId();
    $userIds[$role] = $userId;
    $insertRole->execute([$userId, $role]);
}

$donorRows = [
    ['Asha Donor', 'donor@bloodconnect.test', 'O-', 29, 'Pune', 'Koregaon Park', 18.5362, 73.8939, '0000000000'],
    ['Kabir Shah', 'kabir@bloodconnect.test', 'A+', 34, 'Pune', 'Shivajinagar', 18.5308, 73.8475, '0000000000'],
    ['Nisha Rao', 'nisha@bloodconnect.test', 'B+', 26, 'Pune', 'Kothrud', 18.5074, 73.8077, '0000000000'],
    ['Dev Iyer', 'dev@bloodconnect.test', 'O+', 41, 'Pune', 'Hadapsar', 18.5089, 73.9260, '0000000000'],
    ['Tara Sen', 'tara@bloodconnect.test', 'AB-', 31, 'Pune', 'Aundh', 18.5590, 73.8077, '0000000000'],
];
$insertDonor = $db->prepare(
    'INSERT INTO donor_profiles (user_id, blood_group, age, city, area, latitude, longitude, phone, available)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
);
foreach ($donorRows as [$name, $email, $group, $age, $city, $area, $lat, $lng, $phone]) {
    $userId = $email === 'donor@bloodconnect.test'
        ? $userIds['donor']
        : (function () use ($db, $insertUser, $insertRole, $demoPassword, $name, $email): int {
            $insertUser->execute([$name, $email, $demoPassword]);
            $newId = (int) $db->lastInsertId();
            $insertRole->execute([$newId, 'donor']);
            return $newId;
        })();
    $insertDonor->execute([$userId, $group, $age, $city, $area, $lat, $lng, $phone]);
}

$batch = $db->prepare(
    'INSERT INTO inventory_batches (blood_group, component, units, expires_on, source, created_by)
     VALUES (?, ?, ?, ?, ?, ?)'
);
$audit = $db->prepare(
    'INSERT INTO inventory_audit (batch_id, action, blood_group, component, units, note, actor_id)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
);
$sampleBatches = [
    ['O+', 'RBC', 12, '+24 days', 'Central Hospital'],
    ['O-', 'RBC', 5, '+11 days', 'Central Hospital'],
    ['A+', 'RBC', 9, '+29 days', 'City Blood Bank'],
    ['A-', 'Platelets', 4, '+4 days', 'City Blood Bank'],
    ['B+', 'RBC', 7, '+17 days', 'Central Hospital'],
    ['B-', 'Plasma', 3, '+8 days', 'City Blood Bank'],
    ['AB+', 'Whole Blood', 6, '+31 days', 'Central Hospital'],
    ['AB-', 'Platelets', 2, '+6 days', 'City Blood Bank'],
    ['O+', 'Plasma', 8, '+42 days', 'City Blood Bank'],
];
foreach ($sampleBatches as [$group, $component, $units, $offset, $source]) {
    $expires = (new DateTimeImmutable($offset))->format('Y-m-d');
    $batch->execute([$group, $component, $units, $expires, $source, $userIds['staff']]);
    $audit->execute([(int) $db->lastInsertId(), 'received', $group, $component, $units, 'Demo opening stock', $userIds['staff']]);
}

$request = $db->prepare(
    'INSERT INTO blood_requests
     (requester_id, patient, blood_group, units, urgency, hospital, city, area, latitude, longitude, contact_name, contact_phone)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$request->execute([
    $userIds['requester'], 'Emergency care request', 'O-', 2, 'Critical',
    'Central Hospital', 'Pune', 'Shivajinagar', 18.5308, 73.8475,
    'Mira Requester', '0000000000',
]);
$request->execute([
    $userIds['requester'], 'Scheduled procedure', 'A+', 1, 'Routine',
    'City Medical Centre', 'Pune', 'Deccan', 18.5176, 73.8414,
    'Mira Requester', '0000000000',
]);

$camp = $db->prepare(
    'INSERT INTO camps (title, venue, city, area, latitude, longitude, camp_date, organizer_id, groups_needed, slots_total)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$camp->execute([
    'Give Hope, Share Life', 'Riverside Community Hall', 'Pune', 'Deccan',
    18.5176, 73.8414, (new DateTimeImmutable('+12 days'))->format('Y-m-d'),
    $userIds['staff'], json_encode(['O+', 'O-', 'A+'], JSON_THROW_ON_ERROR), 42,
]);
$camp->execute([
    'Neighbourhood Donor Drive', 'Aundh Civic Centre', 'Pune', 'Aundh',
    18.5590, 73.8077, (new DateTimeImmutable('+21 days'))->format('Y-m-d'),
    $userIds['staff'], json_encode(['B+', 'AB+', 'O+'], JSON_THROW_ON_ERROR), 30,
]);

$notify = $db->prepare('INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)');
foreach ([$userIds['donor']] as $donorId) {
    $notify->execute([$donorId, 'Critical request nearby', 'A compatible O- request is open in Pune. Contact details remain private until you accept.', 'critical']);
}
