<?php
/**
 * Data for the Executive and Leadership dashboards (phase 1: facts the system already records).
 *
 * Read-only. Nothing here reads 1-on-1 preparation answers, notes or raw form answers as text:
 * only counts, statuses, commitment titles (for the leader's own pairs), ARP priorities, QBR
 * decisions, and the numeric course-scoring fields behind the COR capability labels.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

/** @return array{year:int,quarter:int,key:string,label:string,start:string,end:string} */
function xfd_period(int $year, int $quarter): array
{
    $startMonth = ($quarter - 1) * 3 + 1;
    $start = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $startMonth), new DateTimeZone('UTC'));

    return [
        'year' => $year,
        'quarter' => $quarter,
        'key' => $year . '-Q' . $quarter,
        'label' => 'Q' . $quarter . ' ' . $year,
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $start->modify('+3 months')->format('Y-m-d H:i:s'),
    ];
}

function xfd_previous_period(array $p): array
{
    return $p['quarter'] === 1 ? xfd_period($p['year'] - 1, 4) : xfd_period($p['year'], $p['quarter'] - 1);
}

function xfd_current_period(): array
{
    return xfd_period((int) gmdate('Y'), (int) ceil((int) gmdate('n') / 3));
}

/**
 * Quarters in which the company has a QBR or a completed 1-on-1, newest first. A company that has
 * neither yet gets the quarters with form activity, and one with nothing at all the current quarter.
 *
 * @return list<array>
 */
function xfd_period_options(int $companyId): array
{
    static $cache = [];
    if (isset($cache[$companyId])) {
        return $cache[$companyId];
    }

    global $wpdb;
    $p = $wpdb->prefix;
    $rows = array_merge(
        xfd_rows($wpdb->prepare(
            "SELECT DISTINCT YEAR(COALESCE(c.held_at, c.scheduled_at)) AS y, QUARTER(COALESCE(c.held_at, c.scheduled_at)) AS q
             FROM {$p}fusion_one_on_one_conversations c
             JOIN {$p}fusion_one_on_ones o ON o.id = c.one_on_one_id
             WHERE o.company_id = %d AND c.status = 'completed'",
            $companyId
        )),
        xfd_rows($wpdb->prepare(
            "SELECT DISTINCT year AS y, quarter AS q FROM {$p}fusion_qbrs WHERE company_id = %d AND status <> 'archived'",
            $companyId
        ))
    );

    if ($rows === []) {
        $rows = xfd_rows("SELECT DISTINCT YEAR(e.date_created) AS y, QUARTER(e.date_created) AS q FROM {$p}gf_entry e WHERE e.status = 'active' AND " . xfd_entry_in_company_sql($companyId));
    }

    $found = [];
    foreach ($rows as $r) {
        $y = (int) ($r['y'] ?? 0);
        $q = (int) ($r['q'] ?? 0);
        if ($y >= 2000 && $q >= 1 && $q <= 4) {
            $period = xfd_period($y, $q);
            $found[$period['key']] = $period;
        }
    }
    krsort($found);

    return $cache[$companyId] = $found !== [] ? array_values($found) : [xfd_current_period()];
}

function xfd_rows(string $sql): array
{
    global $wpdb;
    $rows = $wpdb->get_results($sql, ARRAY_A);

    return is_array($rows) ? $rows : [];
}

/**
 * Condition: the Gravity Forms entry `e` belongs to this company (stamped with it, or unstamped and
 * made while its author was a member). Same rule as the company reports in Laravel.
 */
function xfd_entry_in_company_sql(int $companyId): string
{
    global $wpdb;
    $p = $wpdb->prefix;

    if (! function_exists('xfusion_memberships_ready') || ! xfusion_memberships_ready()) {
        return $wpdb->prepare(
            "e.created_by IN (SELECT user_id FROM {$p}company_employees WHERE company_id = %d)",
            $companyId
        );
    }

    return $wpdb->prepare(
        "( EXISTS (SELECT 1 FROM {$p}gf_entry_meta m1 WHERE m1.entry_id = e.id AND m1.meta_key = 'xfusion_company_id' AND m1.meta_value = %s)
           OR ( NOT EXISTS (SELECT 1 FROM {$p}gf_entry_meta m2 WHERE m2.entry_id = e.id AND m2.meta_key = 'xfusion_company_id')
                AND EXISTS (SELECT 1 FROM {$p}xfusion_company_memberships xm
                            WHERE xm.user_id = e.created_by AND xm.company_id = %d
                              AND e.date_created >= xm.joined_at
                              AND (xm.left_at IS NULL OR e.date_created < xm.left_at)) ) )",
        (string) $companyId,
        $companyId
    );
}

/** @return array{entries:int,people:int} form activity inside the period */
function xfd_activity(int $companyId, array $period): array
{
    global $wpdb;
    $scope = xfd_entry_in_company_sql($companyId);
    $row = xfd_rows($wpdb->prepare(
        "SELECT COUNT(*) AS entries, COUNT(DISTINCT e.created_by) AS people
         FROM {$wpdb->prefix}gf_entry e
         WHERE e.status = 'active' AND e.date_created >= %s AND e.date_created < %s",
        $period['start'],
        $period['end']
    ) . " AND {$scope}")[0] ?? [];

    return ['entries' => (int) ($row['entries'] ?? 0), 'people' => (int) ($row['people'] ?? 0)];
}

/** @return list<array> 1-on-1 conversations of the company (optionally of one leader) */
function xfd_conversations(int $companyId, int $leaderId = 0): array
{
    global $wpdb;
    $p = $wpdb->prefix . 'fusion_';
    $sql = $wpdb->prepare(
        "SELECT c.id, c.status, COALESCE(c.held_at, c.scheduled_at) AS at, o.leader_user_id, o.employee_user_id
         FROM {$p}one_on_one_conversations c
         JOIN {$p}one_on_ones o ON o.id = c.one_on_one_id
         WHERE o.company_id = %d",
        $companyId
    );
    if ($leaderId > 0) {
        $sql .= $wpdb->prepare(' AND o.leader_user_id = %d', $leaderId);
    }

    return xfd_rows($sql);
}

/** @return list<array> 1-on-1 commitments from conversations before $end */
function xfd_one_on_one_commitments(int $companyId, string $end, int $leaderId = 0): array
{
    global $wpdb;
    $p = $wpdb->prefix . 'fusion_';
    $sql = $wpdb->prepare(
        "SELECT k.id, k.conversation_id, k.title, k.status, k.due_date, k.owner_user_id, COALESCE(c.held_at, c.scheduled_at) AS at
         FROM {$p}one_on_one_commitments k
         JOIN {$p}one_on_one_conversations c ON c.id = k.conversation_id
         JOIN {$p}one_on_ones o ON o.id = c.one_on_one_id
         WHERE o.company_id = %d AND c.status <> 'cancelled'
           AND (COALESCE(c.held_at, c.scheduled_at) IS NULL OR COALESCE(c.held_at, c.scheduled_at) < %s)",
        $companyId,
        $end
    );
    if ($leaderId > 0) {
        $sql .= $wpdb->prepare(' AND o.leader_user_id = %d', $leaderId);
    }

    return xfd_rows($sql . ' ORDER BY k.due_date IS NULL, k.due_date ASC, k.id ASC');
}

/** @return list<array> QBR commitments from QBRs up to and including the period (carried-forward copies excluded) */
function xfd_qbr_commitments(int $companyId, array $period): array
{
    global $wpdb;
    $p = $wpdb->prefix . 'fusion_';

    return xfd_rows($wpdb->prepare(
        "SELECT k.id, k.title, k.status, k.due_date, q.year, q.quarter
         FROM {$p}qbr_commitments k
         JOIN {$p}qbrs q ON q.id = k.qbr_id
         WHERE q.company_id = %d AND q.status <> 'archived' AND k.status <> 'carried_forward'
           AND (q.year < %d OR (q.year = %d AND q.quarter <= %d))",
        $companyId,
        $period['year'],
        $period['year'],
        $period['quarter']
    ));
}

/** @return list<array> */
function xfd_qbrs(int $companyId, array $period): array
{
    global $wpdb;

    return xfd_rows($wpdb->prepare(
        "SELECT id, status FROM {$wpdb->prefix}fusion_qbrs
         WHERE company_id = %d AND year = %d AND quarter = %d AND status <> 'archived'",
        $companyId,
        $period['year'],
        $period['quarter']
    ));
}

/** @return list<array> decisions recorded in the period's QBRs */
function xfd_qbr_decisions(int $companyId, array $period): array
{
    global $wpdb;
    $p = $wpdb->prefix . 'fusion_';

    return xfd_rows($wpdb->prepare(
        "SELECT d.qbr_id, d.decision, d.owner_name, d.impact_area, d.next_step, d.target_date
         FROM {$p}qbr_decisions d
         JOIN {$p}qbrs q ON q.id = d.qbr_id
         WHERE q.company_id = %d AND q.year = %d AND q.quarter = %d AND q.status <> 'archived'
         ORDER BY d.priority_rank ASC, d.id ASC
         LIMIT 8",
        $companyId,
        $period['year'],
        $period['quarter']
    ));
}

/**
 * The company's ARP for the year: the active one, otherwise the newest draft.
 *
 * @return array{arp:?array,priorities:list<array>}
 */
function xfd_arp(int $companyId, int $year): array
{
    global $wpdb;
    $p = $wpdb->prefix . 'fusion_';
    $arp = xfd_rows($wpdb->prepare(
        "SELECT id, year, title, status FROM {$p}arps
         WHERE company_id = %d AND status <> 'archived' AND year <= %d
         ORDER BY (year = %d) DESC, (status = 'active') DESC, year DESC, id DESC LIMIT 1",
        $companyId,
        $year,
        $year
    ))[0] ?? null;

    if ($arp === null) {
        return ['arp' => null, 'priorities' => []];
    }

    return [
        'arp' => $arp,
        'priorities' => xfd_rows($wpdb->prepare(
            "SELECT title, description, status, target_date FROM {$p}arp_strategic_priorities
             WHERE arp_id = %d ORDER BY priority_rank ASC, id ASC",
            (int) $arp['id']
        )),
    ];
}

/**
 * Average (0-5) of one scoring group for a company as it stood at $end: per person the latest answer
 * per form made for this company before $end, weighted like the gauges, then averaged over people.
 *
 * @param  list<array{form_id:int,field_id:int,weight:float}>  $details
 * @return array{average:?float,people:int}
 */
function xfd_group_average(int $companyId, array $details, string $end): array
{
    global $wpdb;
    $p = $wpdb->prefix;

    $details = array_values(array_filter($details, static fn ($d) => $d['form_id'] > 0 && $d['field_id'] > 0 && $d['weight'] > 0));
    if ($details === []) {
        return ['average' => null, 'people' => 0];
    }

    $forms = implode(',', array_unique(array_map(static fn ($d) => (int) $d['form_id'], $details)));
    $scope = xfd_entry_in_company_sql($companyId);
    $latest = xfd_rows($wpdb->prepare(
        "SELECT e.created_by AS user_id, e.form_id, MAX(e.id) AS entry_id
         FROM {$p}gf_entry e
         WHERE e.status = 'active' AND e.created_by > 0 AND e.form_id IN ({$forms}) AND e.date_created < %s",
        $end
    ) . " AND {$scope} GROUP BY e.created_by, e.form_id");
    if ($latest === []) {
        return ['average' => null, 'people' => 0];
    }

    $ids = implode(',', array_map(static fn ($r) => (int) $r['entry_id'], $latest));
    $values = [];
    foreach (xfd_rows("SELECT entry_id, meta_key, meta_value FROM {$p}gf_entry_meta WHERE entry_id IN ({$ids}) AND meta_key REGEXP '^[0-9]'") as $m) {
        $field = (int) explode('.', (string) $m['meta_key'])[0];
        $values[(int) $m['entry_id']][$field] ??= (string) $m['meta_value'];
    }

    $entryOf = [];
    foreach ($latest as $r) {
        $entryOf[(int) $r['user_id']][(int) $r['form_id']] = (int) $r['entry_id'];
    }

    $personal = [];
    foreach ($entryOf as $byForm) {
        $sum = 0.0;
        $weight = 0.0;
        foreach ($details as $d) {
            $entry = $byForm[$d['form_id']] ?? 0;
            $score = $entry > 0 ? xfusion_csg_parse_scale_score($values[$entry][$d['field_id']] ?? null) : null;
            if ($score !== null) {
                $sum += $score * $d['weight'];
                $weight += $d['weight'];
            }
        }
        if ($weight > 0) {
            $personal[] = $sum / $weight;
        }
    }

    return $personal === []
        ? ['average' => null, 'people' => 0]
        : ['average' => array_sum($personal) / count($personal), 'people' => count($personal)];
}

/** @return list<array{name:string,label:string,tone:string,people:int}> the five COR capabilities */
function xfd_capabilities(int $companyId, array $period): array
{
    global $wpdb;
    $groups = xfd_rows("SELECT id, title FROM {$wpdb->prefix}course_scoring_groups");
    $prev = xfd_previous_period($period);
    $out = [];

    foreach (['Alignment', 'Accountability', 'Communication', 'Leadership', 'Execution'] as $name) {
        $groupId = 0;
        foreach ($groups as $g) {
            if (stripos((string) $g['title'], $name) !== false) {
                $groupId = (int) $g['id'];
                break;
            }
        }

        $now = ['average' => null, 'people' => 0];
        $before = $now;
        if ($groupId > 0 && function_exists('xfusion_csg_group_details_for_scoring')) {
            $details = xfusion_csg_group_details_for_scoring($groupId);
            $now = xfd_group_average($companyId, $details, $period['end']);
            $before = xfd_group_average($companyId, $details, $prev['end']);
        }

        if ($now['average'] === null) {
            [$label, $tone] = ['No evidence yet', 'none'];
        } elseif ($before['average'] === null) {
            [$label, $tone] = ['Baseline', 'flat'];
        } elseif ($now['average'] - $before['average'] >= 0.15) {
            [$label, $tone] = ['↗ Strengthening', 'up'];
        } elseif ($now['average'] - $before['average'] <= -0.15) {
            [$label, $tone] = ['↘ Needs attention', 'down'];
        } else {
            [$label, $tone] = ['→ Stable', 'flat'];
        }

        $out[] = ['name' => $name, 'label' => $label, 'tone' => $tone, 'people' => $now['people'], 'average' => (float) $now['average']];
    }

    return $out;
}

/** What happened in one quarter, for the progression card. */
function xfd_quarter_facts(int $companyId, array $period, array $conversations): array
{
    $held = 0;
    foreach ($conversations as $c) {
        if ($c['status'] === 'completed' && $c['at'] !== null && $c['at'] >= $period['start'] && $c['at'] < $period['end']) {
            $held++;
        }
    }
    $activity = xfd_activity($companyId, $period);

    return [
        'one_on_ones' => $held,
        'qbrs' => count(xfd_qbrs($companyId, $period)),
        'decisions' => count(xfd_qbr_decisions($companyId, $period)),
        'entries' => $activity['entries'],
        'people' => $activity['people'],
    ];
}
