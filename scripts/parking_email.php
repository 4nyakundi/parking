<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../includes/security_mail.php';
require_once __DIR__.'/../includes/parking_report_mail.php';

$period = $argv[1] ?? '';
if (!in_array($period, ['daily','weekly'], true)) exit(2);
$weekly = $period === 'weekly';
$end = new DateTimeImmutable($weekly ? 'monday this week midnight' : 'today', new DateTimeZone('Africa/Nairobi'));
$start = $end->modify($weekly ? '-7 days' : '-1 day');
$range = $start->format('j M Y');
if ($weekly) $range .= ' to '.$end->modify('-1 day')->format('j M Y');
$db = get_db();
$bounds = [$start->format('Y-m-d'), $end->format('Y-m-d')];
$query = $db->prepare("SELECT DATE(entry_time) d, COUNT(*) n FROM parking_sessions
    WHERE status IN ('ACTIVE','COMPLETED') AND entry_time >= ? AND entry_time < ? GROUP BY DATE(entry_time)");
$query->execute($bounds);
$days = $query->fetchAll(PDO::FETCH_KEY_PAIR);
$entries = number_format(array_sum($days));
$query = $db->prepare("SELECT COUNT(*) FROM parking_sessions
    WHERE status='COMPLETED' AND exit_time >= ? AND exit_time < ?");
$query->execute($bounds);
$exits = number_format((int)$query->fetchColumn());
$subject = 'Mombasa Mall | '.ucfirst($period).' parking report | '.$range;
$plain = "Car entries: $entries\nCar exits: $exits\n";
if (!$days) {
    $latest = $db->query("SELECT MAX(entry_time) FROM parking_sessions WHERE status IN ('ACTIVE','COMPLETED')")->fetchColumn();
    $subject .= ' | No entry records';
    $plain = "No entries were recorded locally for this period. Actual traffic is unknown.\n"
        . "Latest local entry: ".($latest ?: 'none')."\nRecorded exits: $exits\n";
}
if ($weekly && $days) {
    $plain .= "\nEntries by day\n";
    for ($day = $start; $day < $end; $day = $day->modify('+1 day')) {
        $plain .= $day->format('D j M').': '.number_format((int)($days[$day->format('Y-m-d')] ?? 0))."\n";
    }
}
$plain .= "\nEach visit counts separately. All times are in Kenya time.";
$sections = [];
if ($days || $exits !== '0') {
    $sections = parking_management_sections($weekly, parking_management_metrics($db, $bounds));
    foreach ($sections as $heading => $rows) {
        $plain .= "\n\n$heading\n";
        foreach ($rows as $key => $value) $plain .= "$key: $value\n";
    }
    $plain .= "\n".PARKING_METRIC_NOTE;
}
$html = parking_report_html($weekly, $start, $range, $days, $exits, $latest ?? null, false, $sections);
echo "$subject\n$plain\n";
if (($argv[2] ?? '') === '--send') {
    security_deliver_email(compact('subject','plain','html'), ['info@mombasamall.co.ke','mombasamall01@gmail.com']);
    echo "SMTP accepted report.\n";
}
