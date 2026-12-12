<?php
declare(strict_types=1);
require_once __DIR__ . '/time_slots.php';

/** 公式場コード（1〜24）をキーにした会場名。 */
const BOAT_RACE_VENUES = [
    1 => '桐生',
    2 => '戸田',
    3 => '江戸川',
    4 => '平和島',
    5 => '多摩川',
    6 => '浜名湖',
    7 => '蒲郡',
    8 => '常滑',
    9 => '津',
    10 => '三国',
    11 => 'びわこ',
    12 => '住之江',
    13 => '尼崎',
    14 => '鳴門',
    15 => '丸亀',
    16 => '児島',
    17 => '宮島',
    18 => '徳山',
    19 => '下関',
    20 => '若松',
    21 => '芦屋',
    22 => '福岡',
    23 => '唐津',
    24 => '大村'
];

function calText($v): string
{
    return trim(preg_replace('/[\s\x{00a0}]+/u', ' ', (string) $v));
}

function calMonth(string $v): bool
{
    return (bool) preg_match('/\A20[0-9]{2}(0[1-9]|1[0-2])\z/', $v);
}

function calDate(string $v): bool
{
    return preg_match('/\A(20[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $v, $m) &&
        checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

function calVenues(): array
{
    return BOAT_RACE_VENUES;
}

function calDom(string $html): DOMXPath
{
    if (!class_exists('DOMDocument')) {
        throw new RuntimeException('PHPのDOM拡張が必要です。');
    }
    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    try {
        $ok = $dom->loadHTML(
            '<?xml encoding="UTF-8">' . $html,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        if (!$ok) {
            throw new RuntimeException('HTMLを解析できません。');
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    return new DOMXPath($dom);
}

function calClassify(string $classes): array
{
    $grade = null;
    $series = null;
    foreach (['SG', 'G1', 'G2', 'G3'] as $g) {
        if (preg_match('/(?:is-gradeColor' . $g . '\b|is-' . $g . '[ab]?\b)/', $classes)) {
            $grade = $g;
            break;
        }
    }
    if (
        strpos($classes, 'is-gradeColorIppan') !== false ||
        preg_match('/\bis-ippan\b/', $classes)
    ) {
        $grade = '一般';
    }
    if (strpos($classes, 'is-gradeColorLady') !== false || preg_match('/\bis-lady\b/', $classes)) {
        $series = 'ladies';
        if ($grade === null) {
            $grade = 'G3';
        }
    }
    if (
        strpos($classes, 'is-gradeColorVenus') !== false ||
        preg_match('/\bis-venus\b/', $classes)
    ) {
        $series = 'ladies';
        if ($grade === null) {
            $grade = '一般';
        }
    }
    if (
        strpos($classes, 'is-gradeColorRookie') !== false ||
        strpos($classes, 'is-rookie') !== false
    ) {
        $series = 'rookie';
    }
    // App rule: monthly Takumi cells are displayed as G3 / Masters.
    if (strpos($classes, 'is-gradeColorTakumi') !== false) {
        $grade = 'G3';
        $series = 'masters';
    }
    // Rookie colors alone do not determine the grade.
    return [$grade, $series];
}

function calApplyMastersGrade(array $event): array
{
    if (strpos((string) ($event['source_class'] ?? ''), 'is-gradeColorTakumi') === false) {
        return $event;
    }
    $event['grade'] = 'G3';
    $event['series'] = 'masters';
    // Components drive filtering and badges too, so keep the app rule consistent.
    foreach ($event['components'] ?? [] as $i => $component) {
        $component['grade'] = 'G3';
        $component['series'] = 'masters';
        $event['components'][$i] = $component;
    }
    return $event;
}

function calParseMonth(string $html, string $month): array
{
    if (!calMonth($month)) {
        throw new InvalidArgumentException('年月が不正です。');
    }
    $xp = calDom($html);
    $events = [];
    $seen = [];
    $holidays = [];
    $labels = [];
    foreach ($xp->query('//span[contains(@class,"title2_mainLabel")]') as $label) {
        $labels[] = calText($label->textContent);
    }
    if (!in_array((int) substr($month, 4, 2) . '月のスケジュール', $labels, true)) {
        throw new RuntimeException('公式ページの対象月が一致しません。');
    }
    $selectedYear = $xp->query('//select[@id="TTRMP010A_4"]/option[@selected]')->item(0);
    $selectedMonth = $xp->query('//select[@id="TTRMP010A_5"]/option[@selected]')->item(0);
    if (
        !$selectedYear ||
        !$selectedMonth ||
        $selectedYear->getAttribute('value') . $selectedMonth->getAttribute('value') !== $month
    ) {
        throw new RuntimeException('公式ページの対象年月が一致しません。');
    }
    $base = new DateTimeImmutable(
        substr($month, 0, 4) . '-' . substr($month, 4, 2) . '-01',
        new DateTimeZone('Asia/Tokyo')
    );
    foreach ($xp->query('//table[.//a[contains(@href,"/data/stadium?jcd=")]]') as $table) {
        $ths = $xp->query('./thead/tr/th', $table);
        if ($ths->length < 29) {
            throw new RuntimeException('日付見出しの構造が変更されています。');
        }
        $nums = [];
        for ($i = 1; $i < $ths->length; $i++) {
            if (!preg_match('/^\s*(\d{1,2})/u', $ths->item($i)->textContent, $m)) {
                throw new RuntimeException('日付を読み取れません。');
            }
            $nums[] = (int) $m[1];
        }
        $cursor = ($nums[0] > 15 ? $base->modify('-1 month') : $base)->setDate(
            (int) ($nums[0] > 15 ? $base->modify('-1 month') : $base)->format('Y'),
            (int) ($nums[0] > 15 ? $base->modify('-1 month') : $base)->format('m'),
            $nums[0]
        );
        $dates = [];
        foreach ($nums as $i => $n) {
            if ((int) $cursor->format('j') !== $n) {
                throw new RuntimeException('日付の連続性を確認できません。');
            }
            $dates[] = $cursor->format('Y-m-d');
            if (strpos($ths->item($i + 1)->getAttribute('class'), 'is-sundayColor1') !== false) {
                $holidays[] = $cursor->format('Y-m-d');
            }
            $cursor = $cursor->modify('+1 day');
        }
        foreach ($xp->query('./tbody/tr', $table) as $row) {
            $a = $xp->query('./th//a[contains(@href,"jcd=")]', $row)->item(0);
            if (!$a) {
                continue;
            }
            parse_str(parse_url($a->getAttribute('href'), PHP_URL_QUERY) ?? '', $query);
            $venue = (int) ($query['jcd'] ?? 0);
            if (!isset(calVenues()[$venue]) || isset($seen[$venue])) {
                throw new RuntimeException('会場の構造を確認できません。');
            }
            $seen[$venue] = true;
            $pos = 0;
            foreach ($xp->query('./td', $row) as $cell) {
                $span = $cell->hasAttribute('colspan') ? (int) $cell->getAttribute('colspan') : 1;
                if ($span < 1 || $pos + $span > count($dates)) {
                    throw new RuntimeException('開催日数の構造が不正です。');
                }
                $class = $cell->getAttribute('class');
                if (strpos($class, 'is-gradeColor') !== false) {
                    $title = calText($cell->textContent);
                    $link = $xp->query('.//a[contains(@href,"assen?")]', $cell)->item(0);
                    $start = $dates[$pos];
                    $startKnown = $pos > 0;
                    $source = 'https://www.boatrace.jp/owpc/pc/race/monthlyschedule?ym=' . $month;
                    if ($link) {
                        parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY) ?? '', $q);
                        $hd = (string) ($q['hd'] ?? '');
                        $d = substr($hd, 0, 4) . '-' . substr($hd, 4, 2) . '-' . substr($hd, 6, 2);
                        if (
                            preg_match('/^20\d{6}$/', $hd) &&
                            calDate($d) &&
                            (int) ($q['jcd'] ?? 0) === $venue
                        ) {
                            $start = $d;
                            $startKnown = true;
                            $source =
                                'https://www.boatrace.jp/owpc/pc/race/assen?jcd=' .
                                sprintf('%02d', $venue) .
                                '&hd=' .
                                $hd;
                        }
                    }
                    [$grade, $series] = calClassify($class);
                    $end = $dates[$pos + $span - 1];
                    if ($start > $end || $start < $base->modify('-40 days')->format('Y-m-d')) {
                        throw new RuntimeException('開催期間の整合性を確認できません。');
                    }
                    $events[] = [
                        'venue' => $venue,
                        'venue_name' => calVenues()[$venue],
                        'title' => $title,
                        'start' => $start,
                        'end' => $end,
                        'start_known' => $startKnown,
                        'end_known' => $pos + $span < count($dates),
                        'grade' => $grade,
                        'series' => $series,
                        'source_class' => $class,
                        'source_url' => $source,
                        'components' => []
                    ];
                }
                $pos += $span;
            }
            if ($pos !== count($dates)) {
                throw new RuntimeException('会場のカレンダー日数が一致しません。');
            }
        }
    }
    if (count($seen) !== 24) {
        throw new RuntimeException('全24会場の情報を確認できません。前回のデータを維持します。');
    }
    return [
        'month' => $month,
        'events' => $events,
        'holidays' => array_values(array_unique($holidays))
    ];
}

function calParseGrades(string $html, int $year): array
{
    $xp = calDom($html);
    $out = [];
    $title = $xp
        ->query('//span[contains(@class,"title2_mainLabel") and contains(@class,"year")]')
        ->item(0);
    if (!$title || (int) calText($title->textContent) !== $year) {
        throw new RuntimeException('年間日程の対象年が一致しません。');
    }
    foreach ($xp->query('//tr[td[contains(@class,"td_date")]]') as $row) {
        $date = calText($xp->query('./td[contains(@class,"td_date")]', $row)->item(0)->textContent);
        if (!preg_match('~(\d{2})/(\d{2})\s*[-～〜]\s*(\d{2})/(\d{2})~u', $date, $m)) {
            throw new RuntimeException('年間日程の日付を解析できません。');
        }
        $start = sprintf('%04d-%s-%s', $year, $m[1], $m[2]);
        $end = sprintf('%04d-%s-%s', (int) $m[3] < (int) $m[1] ? $year + 1 : $year, $m[3], $m[4]);
        $image = $xp->query('.//img[contains(@src,"text_place1_")]', $row)->item(0);
        if (!$image || !preg_match('/text_place1_(\d{2})/', $image->getAttribute('src'), $v)) {
            continue;
        }
        $titleCell = $xp->query('./td[contains(@class,"is-alignL")]', $row)->item(0);
        $name = $titleCell ? calText($titleCell->textContent) : '';
        $classes = '';
        foreach ($xp->query('./td', $row) as $td) {
            $classes .= ' ' . $td->getAttribute('class');
        }
        [$grade, $series] = calClassify($classes);
        if (!$grade || !calDate($start) || !calDate($end) || $name === '') {
            throw new RuntimeException('年間日程の項目を確認できません。');
        }
        if (
            $series === null &&
            preg_match(
                '/レディースチャンピオン|レディースチャレンジカップ|クイーンズクライマックス/u',
                $name
            )
        ) {
            $series = 'ladies';
        }
        $out[] = [
            'venue' => (int) $v[1],
            'title' => $name,
            'start' => $start,
            'end' => $end,
            'grade' => $grade,
            'series' => $series
        ];
    }
    if (!$out) {
        throw new RuntimeException('年間グレード日程が未取得です。');
    }
    return $out;
}

function calMerge(array $months, array $grades, string $target): array
{
    $all = [];
    foreach ($months as $data) {
        foreach ($data['events'] as $e) {
            $all[] = $e;
        };
    }
    usort(
        $all,
        fn($a, $b) => [$a['venue'], $a['start'], $a['end']] <=> [
            $b['venue'],
            $b['start'],
            $b['end']
        ]
    );
    $merged = [];
    foreach ($all as $e) {
        $found = false;
        foreach ($merged as &$old) {
            if (
                $e['venue'] === $old['venue'] &&
                $e['start'] <= $old['end'] &&
                $e['end'] >= $old['start']
            ) {
                // Monthly views overlap: use confirmed boundaries and keep the title from a named cell.
                if ($e['start'] < $old['start']) {
                    $old['start'] = $e['start'];
                    $old['start_known'] = $e['start_known'];
                } elseif ($e['start'] === $old['start']) {
                    $old['start_known'] = $old['start_known'] || $e['start_known'];
                }
                if ($e['end'] > $old['end']) {
                    $old['end'] = $e['end'];
                    $old['end_known'] = $e['end_known'];
                } elseif ($e['end'] === $old['end']) {
                    $old['end_known'] = $old['end_known'] || $e['end_known'];
                }
                if ($e['title'] !== '' && $old['title'] === '') {
                    foreach (['title', 'source_url', 'grade', 'series', 'source_class'] as $key) {
                        $old[$key] = $e[$key];
                    };
                }
                $found = true;
                break;
            }
        }
        unset($old);
        if (!$found) {
            $merged[] = $e;
        }
    }
    $start = substr($target, 0, 4) . '-' . substr($target, 4, 2) . '-01';
    $end = (new DateTimeImmutable($start))->format('Y-m-t');
    $out = [];
    foreach ($merged as $e) {
        if ($e['end'] < $start || $e['start'] > $end) {
            continue;
        }
        foreach ($grades as $g) {
            if (
                $g['venue'] === $e['venue'] &&
                $g['start'] <= $e['end'] &&
                $g['end'] >= $e['start']
            ) {
                $e['components'][] = $g;
            }
        }
        $unique = [];
        foreach ($e['components'] as $c) {
            $unique[
                $c['start'] . '|' . $c['end'] . '|' . $c['grade'] . '|' . ($c['series'] ?? '')
            ] = $c;
        }
        $e['components'] = array_values($unique);
        if ($e['components']) {
            $gs = array_unique(array_column($e['components'], 'grade'));
            if (count($gs) === 1) {
                $e['grade'] = reset($gs);
            }
        }
        $e['id'] = 'meeting-' . $e['venue'] . '-' . str_replace('-', '', $e['start']);
        if ($e['title'] === '') {
            $e['title'] = '開催名未確認';
        }
        $out[] = calApplyMastersGrade($e);
    }
    return $out;
}


final class CalendarDenied extends RuntimeException {}

/** Cache responses for this run only. Never retry denied requests. */
function officialPage(string $page, string $query): string
{
    return fetchCalendarUrl("https://www.boatrace.jp/$page?$query");
}

function fetchCalendarUrl(string $url): string
{
    static $pages = [];
    if (isset($pages[$url])) return $pages[$url];
    if ($pages) sleep(1);
    $process = proc_open(['curl','--disable','--silent','--show-error','--proto','=https',
        '--connect-timeout','8','--max-time','25','--max-filesize','3000000',
        '--user-agent','RaceCalendar/1.0','--write-out',"\n%{http_code}",$url],
        [1=>['pipe','w'],2=>STDERR], $pipes);
    if (!is_resource($process)) throw new RuntimeException('curlを開始できません。');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    $status = substr((string)$output,-3);
    if (in_array($status,['401','403','429'],true)) throw new CalendarDenied("HTTP $status $url");
    if ($exit !== 0 || $status !== '200') throw new RuntimeException("取得失敗 curl=$exit HTTP=$status $url");
    $body = substr($output,0,-4);
    $pages[$url] = $body;
    return $body;
}

function mobileMeetings(string $html, string $month): array
{
    $xp = calDom($html);
    $year = (int)substr($month, 0, 4);
    $number = (int)substr($month, 4);
    $selected = fn(string $id) => $xp->evaluate('string(//select[@id="TTRMS010A_2:TTRMS010A_'.$id.'"]/option[@selected]/@value)');
    if ($selected('4').$selected('5') !== $month) throw new RuntimeException('スマホ版の対象年月が不一致です。');
    $date = static function(string $md) use ($year, $number): string {
        [$m, $d] = explode('/', $md);
        $y = $year + ($number === 12 && $m === '01' ? 1 : 0) - ($number === 1 && $m === '12' ? 1 : 0);
        $out = "$y-$m-$d";
        if (!calDate($out)) throw new RuntimeException("日付不正 $out");
        return $out;
    };
    $seen = $meetings = [];
    foreach ($xp->query('//div[contains(@class,"balTable--toggle")]') as $block) {
        $name = preg_replace('/\s+/u','',$xp->evaluate('string(.//p[@class="balTable__betType"])',$block));
        $venue = array_search($name, calVenues(), true);
        if (!$venue || isset($seen[$venue])) throw new RuntimeException("会場の構成不一致 $name");
        $seen[$venue] = true;
        foreach ($xp->query('.//li/dl', $block) as $dl) {
            $period = calText($xp->evaluate('string(dt)', $dl));
            if (!preg_match('~^(\d\d/\d\d) - (\d\d/\d\d)$~', $period, $p)) throw new RuntimeException("期間不明 $period");
            $title = calText($xp->evaluate('string(dd)', $dl));
            $start = $date($p[1]); $end = $date($p[2]);
            if (!$title || $end < $start) throw new RuntimeException("開催情報不正 $name $period");
            $meetings[$venue][] = compact('start','end','title');
        }
    }
    // The mobile list omits idle venues. buildCalendar matches every in-month PC event both ways.
    return $meetings;
}

function buildCalendar(string $month, callable $fetch): array
{
    $pc = 'owpc/pc/race/monthlyschedule';
    $query = 'ym='.$month;
    $table = calParseMonth($fetch($pc, $query), $month);
    $first = substr($month,0,4).'-'.substr($month,4,2).'-01';
    $last = (new DateTimeImmutable($first))->format('Y-m-t');
    $listed = mobileMeetings($fetch('owsp/sp/race/monthlyschedule', $query), $month);
    $rows = [];
    foreach ($table['events'] as $row) {
        if ($row['end'] < $first || $row['start'] > $last) continue;
        $v = $row['venue'];
        $matches = array_filter($listed[$v] ?? [], fn($other) => $other['start'] <= $row['end'] && $other['end'] >= $row['start']);
        if (count($matches) !== 1) throw new RuntimeException("PC版とスマホ版の日程が不一致です。会場 $v");
        $key = array_key_first($matches);
        $other = $matches[$key];
        if (($row['title'] !== '' && $row['title'] !== $other['title']) ||
            ($row['start_known'] && $row['start'] !== $other['start']) ||
            ($row['end_known'] && $row['end'] !== $other['end'])) throw new RuntimeException("開催名または日程が不一致です。会場 $v");
        unset($listed[$v][$key]);
        $rows[] = array_merge($row, $other, ['start_known'=>true, 'end_known'=>true]);
    }
    if (!$rows || array_filter($listed)) throw new RuntimeException('両方の公式ページの全開催を照合できません。');
    $years = array_unique(array_map(fn($e)=>substr($e['start'],0,4), $rows));
    $grades = [];
    foreach ($years as $year) {
        foreach (['01','02','03','05'] as $category) {
            $grades = array_merge($grades, calParseGrades($fetch('owpc/pc/race/gradesch', "year=$year&hcd=$category"), (int)$year));
        }
    }
    $events = calMerge([['events'=>$rows]], $grades, $month);
    if (count($rows) !== count($events)) throw new RuntimeException('開催日程に重複があります。');
    return ['schema_version'=>1, 'month'=>$month,
        'fetched_at'=>(new DateTimeImmutable('now',new DateTimeZone('Asia/Tokyo')))->format(DATE_ATOM),
        'source_url'=>"https://www.boatrace.jp/$pc?$query", 'events'=>$events,
        'holidays'=>$table['holidays'], 'warnings'=>[]];
}

function saveCandidate(array $data, string $directory, ?callable $slotFetcher = null): void
{
    $m = $data['month'];
    $dir = $directory.'/'.substr($m,0,4);
    $path = $dir.'/'.substr($m,4,2).'.json';
    $old = is_file($path) ? json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
    $data = attachTimeSlots($data, $old, $slotFetcher ?? 'fetchCalendarUrl');
    $before = array_column($old['events'] ?? [], null, 'id');
    $after = array_column($data['events'], null, 'id');
    $changed = count(array_filter(array_intersect_key($after,$before), fn($e)=>$e != $before[$e['id']]));
    printf("%s: %d開催、追加 %d・変更 %d・削除 %d\n", $m, count($after), count(array_diff_key($after,$before)), $changed, count(array_diff_key($before,$after)));
    if (!is_dir($dir) && !mkdir($dir,0755,true)) throw new RuntimeException("作成失敗 $dir");
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
    $tmp = tempnam($dir, '.month-');
    if (!$tmp) throw new RuntimeException('一時ファイルの作成失敗');
    try {
        if (file_put_contents($tmp,$json) !== strlen($json) || !rename($tmp,$path)) throw new RuntimeException("保存失敗 $path");
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

// Fixed dates in addition to the last day of each month (Japan time).
const MIDNIGHT_SYNC_DAYS = [1, 11, 21];

function midnightSyncDue(DateTimeImmutable $now, string $trigger): bool
{
    $inJapan = $now->setTimezone(new DateTimeZone('Asia/Tokyo'));
    $day = (int)$inJapan->format('j');
    return $trigger !== 'schedule'
        || in_array($day, MIDNIGHT_SYNC_DAYS, true)
        || $day === (int)$inJapan->format('t');
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $selected = $argv[1] ?? '';
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
    $firstOfMonth = $now->modify('first day of this month');
    $months = $selected === '' ? array_map(fn($i)=>$firstOfMonth->modify("+$i month")->format('Ym'), [0,1,2]) : [$selected];
    $failed = false;
    $denied = false;
    foreach ($months as $month) {
        try {
            if (!calMonth($month)) throw new InvalidArgumentException('年月はYYYYMM形式で指定してください。');
            saveCandidate(buildCalendar($month, 'officialPage'), dirname(__DIR__).'/docs/calendar/v1');
        } catch (Throwable $e) {
            fwrite(STDERR, "$month: ".$e->getMessage()."\n");
            $failed = true;
            if ($e instanceof CalendarDenied) {
                $denied = true;
                break;
            }
        }
    }
    $midnightDue = midnightSyncDue($now, (string)getenv('GITHUB_EVENT_NAME'));
    if (!$midnightDue) echo "ミッドナイト: 定期取得の対象日外です。\n";
    if ($midnightDue && !$denied && ($selected === '' || calMonth($selected))) {
        try {
            require_once __DIR__ . '/midnight.php';
            $html = officialPage('extent/common/midnightboatrace/index.php', 'utm_source=chatgpt.com');
            saveMidnightSeason($html, dirname(__DIR__) . '/docs/calendar/v1/midnight.json');
        } catch (Throwable $e) {
            fwrite(STDERR, 'ミッドナイト: ' . $e->getMessage() . PHP_EOL);
            $failed = true;
        }
    }
    exit($failed ? 1 : 0);
}
