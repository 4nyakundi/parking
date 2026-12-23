<?php
declare(strict_types=1);

function parking_management_metrics(PDO $db, array $bounds): array
{
    $run = static function(string $sql) use ($db, $bounds): PDOStatement {
        $q = $db->prepare($sql);
        $q->execute($bounds);
        return $q;
    };
    $entries = "s.status IN ('ACTIVE','COMPLETED') AND s.entry_time >= ? AND s.entry_time < ?";
    $hours = $run("SELECT HOUR(s.entry_time) hr, COUNT(*) arrivals,
        SUM(TRIM(s.driver_name) NOT IN ('','Uncollected Driver','Unknown','N/A','Guest')) guests
        FROM parking_sessions s WHERE $entries GROUP BY hr ORDER BY arrivals DESC, hr")->fetchAll(PDO::FETCH_ASSOC);
    $stays = $run("SELECT ROUND(AVG(TIMESTAMPDIFF(SECOND,entry_time,exit_time))/60) minutes_avg,
        SUM(TIMESTAMPDIFF(SECOND,entry_time,exit_time)>=14400) long_stays,
        SUM(TIMESTAMPDIFF(SECOND,entry_time,exit_time)>=86400) review_count
        FROM parking_sessions WHERE status='COMPLETED' AND exit_time>=? AND exit_time<?
        AND exit_time>=entry_time AND driver_name<>'Uncollected Driver'")->fetch(PDO::FETCH_ASSOC);
    $places = $run("SELECT TRIM(COALESCE(v.destination_name,s.destination)) place,
        COUNT(DISTINCT s.id) visits FROM parking_sessions s
        LEFT JOIN visit_destinations v ON v.entity_type='session' AND v.entity_id=s.id
        WHERE $entries GROUP BY place
        HAVING place NOT IN ('','Direct Exit','Unknown','N/A','Not specified','Other','Unspecified')
        ORDER BY visits DESC, place LIMIT 3")->fetchAll(PDO::FETCH_KEY_PAIR);
    return [$hours ? array_sum(array_column($hours,'guests')) : null, $stays['minutes_avg'],
        $stays['long_stays'], $hours[0]['hr'] ?? null, $hours[0]['arrivals'] ?? null, $places, $stays['review_count']];
}

function parking_management_sections(bool $weekly, array $metrics): array
{
    [$guests,$minutes,$long,$hour,$arrivals,$places] = $metrics;
    $rows = [];
    if ($guests !== null) $rows['Guest check-ins'] = number_format($guests);
    $rows['Average parking time'] = $minutes === null ? 'Unavailable' :
        ($minutes < 1 ? 'Under 1 min' : ($minutes >= 60 ? intdiv((int)$minutes,60).' hr ' : '').($minutes % 60).' min');
    if ($long !== null) $rows['Stays of 4+ hours'] = number_format((int)$long);
    if (!empty($metrics[6])) $rows['Review stays of 24+ hours included in average'] = number_format((int)$metrics[6]);
    if ($hour !== null) {
        $rows['Busiest arrival hour'] = sprintf('%02d:00–%02d:00', $hour, ($hour+1)%24);
        $rows[$weekly ? 'Arrivals in that hour across the week' : 'Arrivals in that hour'] = number_format((int)$arrivals);
    }
    $sections = ['Management overview' => $rows];
    if ($guests !== null) {
        $sections['Top intended destinations'] = $places ? array_map('number_format',$places) : ['No named destinations'=>'—'];
    }
    return $sections;
}

const PARKING_METRIC_NOTE = 'Guest check-ins count visits with a recorded driver name. Repeat visits count again. Passenger numbers are unavailable. Parking times use completed stays with valid times. Drivers can select several destinations, so counts may overlap and do not confirm store visits.';

function parking_report_html(bool $weekly, DateTimeImmutable $start, string $range,
    array $days, string $exits, ?string $latest, bool $sample = false, array $sections = []): string
{
    $title = $weekly ? 'Weekly parking report' : 'Daily parking report';
    $range = htmlspecialchars($range);
    $exits = htmlspecialchars($exits);
    $entries = $days ? number_format(array_sum($days)) : '&mdash;';
    $note = $sample ? '<p style="color:#865200;background:#fff6df;padding:12px;border-radius:8px">Sample only &middot; Illustrative figures</p>' : '';
    $details = '';
    if (!$days) {
        $date = $latest ? (new DateTimeImmutable($latest))->format('j M Y, g:i A') : 'None';
        $note .= <<<HTML
        <div style="margin-bottom:18px;padding:16px;background:#fff8e8;border:1px solid #f2d597;border-radius:10px;color:#794907;line-height:1.6">
        <strong>No entry records for this period</strong><br>Actual traffic is unknown. Please check the parking system.<br>Latest local entry: $date</div>
        HTML;
    } elseif ($weekly) {
        $peak = max($days);
        $rows = '';
        for ($i = 0; $i < 7; $i++) {
            $day = $start->modify("+$i days");
            $label = $day->format('D j M');
            $count = (int)($days[$day->format('Y-m-d')] ?? 0);
            $value = number_format($count);
            $width = max(1, round(100 * $count / max(1, $peak)));
            $color = $count === (int)$peak ? '#008573' : '#71b5ee';
            $bar = $count ? "<div style='width:$width%;background:$color;height:9px;line-height:9px;border-radius:6px'>&nbsp;</div>" : '';
            $rows .= <<<HTML
            <tr><td style="padding:9px 0">$label</td><td width="43%"><div style="background:#edf2f7;border-radius:6px;height:9px">$bar</div></td>
            <td align="right" style="font-weight:bold">$value</td></tr>
            HTML;
        }
        $details = <<<HTML
        <h2 style="font-size:17px;margin:24px 0 8px">Entries by day</h2>
        <table width="100%" cellpadding="0" cellspacing="0" aria-label="Daily entries" style="font-size:14px;color:#122c46">$rows</table>
        <p style="font-size:13px;color:#007564;margin:8px 0">Teal marks the highest recorded count.</p>
        HTML;
    }
    $summary = '';
    foreach ($sections as $heading => $rows) {
        $summary .= '<h2 style="font-size:17px;margin:22px 0 10px">'.htmlspecialchars($heading).'</h2>
            <table width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #d8e2ec;border-radius:12px;font-size:14px;color:#122c46">';
        foreach ($rows as $key => $value) {
            $summary .= '<tr><td style="padding:11px 12px;border-bottom:1px solid #edf2f7">'.htmlspecialchars((string)$key).
                '</td><td align="right" style="padding:11px 12px;color:#1167b5;font-weight:bold;border-bottom:1px solid #edf2f7">'.htmlspecialchars($value).'</td></tr>';
        }
        $summary .= '</table>';
    }
    $caption = $sections ? PARKING_METRIC_NOTE : 'Each visit counts separately. A car may enter on one day and leave on another.';
    return <<<HTML
    <!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>$title</title></head>
    <body style="margin:0;background:#edf2f7;color:#122c46;font-family:Arial,sans-serif">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center" style="padding:28px 12px">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#fff;border:1px solid #d8e2ec;border-radius:16px">
    <tr><td style="padding:26px;background:#102c48;color:#fff;border-radius:15px 15px 0 0;border-bottom:4px solid #58b3f5">
    <div style="font-size:12px;font-weight:bold;letter-spacing:2px">MOMBASA MALL PARKING</div>
    <h1 style="margin:14px 0 6px;font-size:24px">$title</h1><div style="color:#bcd6ee">$range</div></td></tr>
    <tr><td style="padding:22px">$note
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>
    <td width="48%" align="center" style="padding:18px 0;background:#edf6ff;border:1px solid #c1def7;border-radius:12px;color:#1167b5">
    <strong style="font-size:14px">Car entries</strong><div style="font-size:30px;font-weight:bold;margin-top:6px">$entries</div></td>
    <td width="4%"></td>
    <td width="48%" align="center" style="padding:18px 0;background:#edfaf6;border:1px solid #b9e7dc;border-radius:12px;color:#007564">
    <strong style="font-size:14px">Car exits</strong><div style="font-size:30px;font-weight:bold;margin-top:6px">$exits</div></td>
    </tr></table>$summary$details
    <p style="margin:20px 0 0;font-size:13px;line-height:1.6;color:#46617a">$caption</p>
    </td></tr><tr><td style="padding:18px 22px;border-top:1px solid #d8e2ec;background:#f7fafd;border-radius:0 0 15px 15px;font-size:12px;line-height:1.6;color:#526981">
    <strong>Mombasa Mall Parking</strong><br>Automated report &middot; Kenya time (EAT)</td></tr>
    </table></td></tr></table></body></html>
    HTML;
}
