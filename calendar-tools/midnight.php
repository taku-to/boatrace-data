<?php
declare(strict_types=1);

/** Read the schedule used by the official annual calendar, without executing page scripts. */
function midnightSeason(string $html): array
{
    $xp = calDom($html);
    $months = [];
    foreach ($xp->query('//*[contains(concat(" ", normalize-space(@class), " "), " calendar-annual ")]/@data-ym') as $attr) {
        $months[] = $attr->value;
    }
    if (count($months) !== 12 || !preg_match('/^(20\d\d)-04$/D', $months[0], $year)) {
        throw new RuntimeException('公式年間カレンダーの対象年度を確認できません。');
    }
    $first = new DateTimeImmutable($months[0] . '-01');
    foreach ($months as $i => $month) {
        if ($first->modify("+$i months")->format('Y-m') !== $month) {
            throw new RuntimeException('公式年間カレンダーの月が連続していません。');
        }
    }
    $schedules = [];
    foreach ($xp->query('//script[not(@src)]') as $script) {
        if (preg_match('/\bconst\s+schedule\s*=\s*\[(.*?)\]\s*(?:\.sort\s*\(|;)/s', $script->textContent, $match)) {
            $schedules[] = $match[1];
        }
    }
    if (count($schedules) !== 1) throw new RuntimeException('開催一覧を特定できません。');
    $rows = [];
    $byVenue = array_flip(calVenues());
    $input = trim($schedules[0], " \t\r\n,");
    while ($input !== '') {
        // Reject incomplete or unrecognized entries so they cannot replace a valid season.
        if (!preg_match('/\A\{([^{}]*)\}\s*(,|\z)\s*/s', $input, $m)) {
            throw new RuntimeException('開催一覧の形式が変更されています。');
        }
        $input = substr($input, strlen($m[0]));
        foreach (['label', 'start', 'end'] as $key) {
            if (!preg_match("~(?:^|,)\\s*$key\\s*:\\s*'([^']+)'~u", $m[1], $field)) {
                throw new RuntimeException("開催一覧の $key を読み取れません。");
            }
            $fields[$key] = $field[1];
        }
        $venue = $byVenue[preg_replace('/^ボートレース/u', '', $fields['label'])] ?? null;
        if (!$venue) throw new RuntimeException('開催場を照合できません。');
        foreach (['start', 'end'] as $key) {
            if (!preg_match('~^(20\d\d)/(\d{1,2})/(\d{1,2})$~D', $fields[$key], $d) ||
                !checkdate((int)$d[2], (int)$d[3], (int)$d[1])) {
                throw new RuntimeException('開催日付が不正です。');
            }
            $fields[$key] = sprintf('%04d-%02d-%02d', $d[1], $d[2], $d[3]);
        }
        $start = $fields['start'];
        $end = $fields['end'];
        if ($end < $start || !in_array(substr($start, 0, 7), $months, true)) {
            throw new RuntimeException('開催期間と年度が整合しません。');
        }
        if (isset($rows["$venue:$start"])) throw new RuntimeException('開催が重複しています。');
        $rows["$venue:$start"] = compact('venue', 'start', 'end');
    }
    if (!$rows) throw new RuntimeException('開催が0件のため更新しません。');
    usort($rows, fn($a, $b) => [$a['start'], $a['venue']] <=> [$b['start'], $b['venue']]);
    return [$year[1], $rows];
}

function saveMidnightSeason(string $html, string $path): void
{
    [$season, $rows] = midnightSeason($html);
    $index = is_file($path) ? json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)
        : ['schema_version' => 1, 'seasons' => []];
    if (($index['schema_version'] ?? null) !== 1 || !is_array($index['seasons'] ?? null)) {
        throw new RuntimeException('保存済みのミッドナイト一覧を読み取れません。');
    }
    printf("ミッドナイト %s年度: %d開催\n", $season, count($rows));
    if (($index['seasons'][$season] ?? null) === $rows) return;
    $index['seasons'][$season] = $rows;
    ksort($index['seasons']);
    $json = json_encode($index, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    $tmp = tempnam(dirname($path), '.midnight-');
    if ($tmp === false) throw new RuntimeException('一時ファイルを作成できません。');
    try {
        if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $path)) {
            throw new RuntimeException('ミッドナイト一覧の保存に失敗しました。');
        }
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}
