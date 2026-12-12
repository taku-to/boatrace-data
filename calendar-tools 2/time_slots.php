<?php
declare(strict_types=1);

// 本場開催日程の開催セルのみを利用。時刻・場名・季節からは推定しない。
function slotScheduleUrl(string $month): string
{
    if (!calMonth($month)) throw new InvalidArgumentException('年月が不正です。');
    return 'https://www.motorboatracing-association.jp/cgi-bin/kaisai.cgi?MONTH=' .
        (int)substr($month, 4) . '&YEAR=' . substr($month, 0, 4);
}

function slotKey(array $event): string
{
    return $event['venue'] . ':' . $event['start'] . ':' . $event['end'];
}

function parseSlotSchedule(string $html, string $month): array
{
    $xp = calDom($html);
    foreach (['YEAR' => substr($month, 0, 4), 'MONTH' => substr($month, 4)] as $field => $expected) {
        $selected = $xp->query("//select[@name='$field']/option[@selected]");
        if ($selected->length !== 1 || (int)$selected->item(0)->getAttribute('value') !== (int)$expected) {
            throw new RuntimeException("本場開催日程の年月が一致しません ($month)");
        }
    }
    $labels = ['モーニング'=>'morning', 'サマータイム'=>'summer', 'ナイター'=>'night', 'ミッドナイト'=>'midnight'];
    $first = substr($month,0,4).'-'.substr($month,4).'-01';
    $last = (new DateTimeImmutable($first))->format('Y-m-t');
    $index = [];
    $marked = 0;
    foreach (calVenues() as $id => $name) {
        $rows = $xp->query("//tr[@id='tr_jo{$id}_1']");
        if ($rows->length !== 1 || preg_replace('/[\s　]+/u', '', calText($xp->evaluate('string(./th)', $rows->item(0)))) !== $name) {
            throw new RuntimeException("本場開催日程の会場が一致しません ($id)");
        }
        foreach ($xp->query('./td[@title][.//a]', $rows->item(0)) as $cell) {
            if (!preg_match('~(20\d\d)/(\d{1,2})/(\d{1,2})\s*～\s*(20\d\d)/(\d{1,2})/(\d{1,2})\s*$~u', $cell->getAttribute('title'), $d)) continue;
            $start = sprintf('%04d-%02d-%02d', $d[1],$d[2],$d[3]);
            $end = sprintf('%04d-%02d-%02d', $d[4],$d[5],$d[6]);
            if (!calDate($start) || !calDate($end) || $start > $end || $start > $last || $end < $first) continue;
            $seen = [];
            foreach ($xp->query('.//img', $cell) as $img) {
                $alt = calText($img->getAttribute('alt'));
                if (isset($labels[$alt])) $seen[$labels[$alt]] = true;
                elseif (!in_array($alt, ['ルーキー','レディース／ヴィーナス','匠','3days'], true)) $seen['unknown'] = true;
            }
            $slot = !$seen ? 'day' : (count($seen) === 1 ? array_key_first($seen) : 'unknown');
            if (!in_array($slot, ['day','unknown'], true)) ++$marked;
            $key = "$id:$start:$end";
            $index[$key] = isset($index[$key]) ? 'unknown' : $slot;
        }
    }
    if (!$marked) throw new RuntimeException("本場開催日程の時間帯を確認できません ($month)");
    return $index;
}

function attachTimeSlots(array $data, array $old, callable $fetch): array
{
    static $denied = false;
    $month = $data['month'];
    $url = slotScheduleUrl($month);
    $slots = [];
    $cached = [];
    try {
        if ($denied) throw new RuntimeException('同一実行内の再取得を見送りました。');
        $slots = parseSlotSchedule($fetch($url), $month);
        $data['time_slot_source'] = $url;
    } catch (Throwable $e) {
        if ($e instanceof CalendarDenied) $denied = true;
        echo "::warning::$month 時間帯の取得失敗 " . $e->getMessage() . "\n";
        foreach ($old['events'] ?? [] as $event) {
            if (in_array($event['time_slot'] ?? '', ['morning','day','summer','night','midnight'], true)) {
                $cached[slotKey($event)] = $event['time_slot'];
            }
        }
    }
    $kept = 0;
    $missing = 0;
    foreach ($data['events'] as &$event) {
        $key = slotKey($event);
        $slot = $slots[$key] ?? $cached[$key] ?? 'unknown';
        if (isset($cached[$key])) ++$kept;
        if ($slot === 'unknown') ++$missing;
        // 初回の通信失敗時は旧形式を保ち、受信側の初期データで補えるようにする。
        if ($slots || isset($cached[$key])) $event['time_slot'] = $slot;
    }
    unset($event);
    printf("%s 時間帯: 照合 %d・前回維持 %d・未確認 %d\n", $month, count($data['events'])-$kept-$missing, $kept, $missing);
    if ($kept || $missing) $data['warnings'][] = "時間帯は前回維持 {$kept}件・未確認 {$missing}件です。";
    return $data;
}
