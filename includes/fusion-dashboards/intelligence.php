<?php
/**
 * Intelligence sections of the Executive and Leadership dashboards, with links to their source.
 *
 * Nothing is generated here. Every line shown is taken from what already exists: the AI synthesis
 * of a Quarterly Business Review, the AI synthesis of a completed 1-on-1 (only for that 1-on-1's
 * leader and WordPress administrators), or what leadership wrote in the Annual Readiness Plan.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

/** Address of the published page that carries a wizard shortcode, opened on one record. '' if there is none. */
function xfd_source_url(string $shortcode, array $args): string
{
    static $pages = [];
    global $wpdb;

    if (! array_key_exists($shortcode, $pages)) {
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'page' AND post_status = 'publish' AND post_content LIKE %s
             ORDER BY ID ASC LIMIT 1",
            '%' . $wpdb->esc_like('[' . $shortcode) . '%'
        ));
        $pages[$shortcode] = $id > 0 ? (string) get_permalink($id) : '';
    }

    return $pages[$shortcode] !== '' ? add_query_arg($args, $pages[$shortcode]) : '';
}

/**
 * Flatten one section of an AI output into short lines. Sections come as a string, a list of
 * strings, a list of objects, or {items: [...]}.
 *
 * @param  mixed  $value
 * @return list<string>
 */
function xfd_lines($value): array
{
    if (is_string($value)) {
        $text = trim(wp_strip_all_tags($value));

        return $text === '' ? [] : [$text];
    }
    if (! is_array($value)) {
        return [];
    }
    if (isset($value['items'])) {
        return xfd_lines($value['items']);
    }
    foreach (['text', 'title', 'description', 'summary', 'risk', 'opportunity', 'name'] as $key) {
        if (isset($value[$key]) && is_string($value[$key]) && trim($value[$key]) !== '') {
            return xfd_lines($value[$key]);
        }
    }

    $out = [];
    foreach ($value as $k => $item) {
        if (is_int($k)) {
            $out = array_merge($out, xfd_lines($item));
        }
    }

    return $out;
}

/**
 * Latest AI synthesis of each QBR of the company in the quarter. Published QBRs when there are any,
 * otherwise the unpublished ones, marked as draft.
 *
 * @return list<array{synthesis:array,label:string,url:string}>
 */
function xfd_qbr_syntheses(int $companyId, array $period): array
{
    global $wpdb;
    $p = $wpdb->prefix . 'fusion_';
    $rows = xfd_rows($wpdb->prepare(
        "SELECT q.id, q.status, s.synthesis
         FROM {$p}qbrs q
         JOIN {$p}qbr_ai_syntheses s ON s.id = (SELECT MAX(s2.id) FROM {$p}qbr_ai_syntheses s2 WHERE s2.qbr_id = q.id)
         WHERE q.company_id = %d AND q.year = %d AND q.quarter = %d AND q.status <> 'archived'
         ORDER BY q.id ASC",
        $companyId,
        $period['year'],
        $period['quarter']
    ));

    $closed = array_values(array_filter($rows, static fn ($r) => $r['status'] === 'closed'));
    $out = [];
    foreach ($closed !== [] ? $closed : $rows as $r) {
        $s = json_decode((string) $r['synthesis'], true);
        if (! is_array($s) || $s === []) {
            continue;
        }
        $out[] = [
            'synthesis' => $s,
            'label' => $period['label'] . ' QBR' . ($r['status'] === 'closed' ? '' : ' (draft)'),
            'url' => xfd_source_url('fusion_qbr_wizard', ['qbr_id' => (int) $r['id']]),
        ];
    }

    return $out;
}

/** @return list<array{text:string,label:string,url:string}> */
function xfd_qbr_items(array $syntheses, array $keys): array
{
    $out = [];
    foreach ($syntheses as $src) {
        foreach ($keys as $key) {
            foreach (xfd_lines($src['synthesis'][$key] ?? null) as $text) {
                $out[] = ['text' => $text, 'label' => $src['label'], 'url' => $src['url']];
            }
        }
    }

    return $out;
}

/** @return list<array{text:string,label:string,url:string}> what the plan itself says, by learning type */
function xfd_arp_items(array $arp, string $type): array
{
    global $wpdb;
    if ($arp['arp'] === null) {
        return [];
    }

    $label = (int) $arp['arp']['year'] . ' Annual Readiness Plan' . ($arp['arp']['status'] === 'draft' ? ' (draft)' : '');
    $url = xfd_source_url('fusion_arp_wizard', ['arp_id' => (int) $arp['arp']['id']]);
    $out = [];
    foreach (xfd_rows($wpdb->prepare(
        "SELECT description FROM {$wpdb->prefix}fusion_arp_learnings WHERE arp_id = %d AND type = %s ORDER BY id ASC",
        (int) $arp['arp']['id'],
        $type
    )) as $r) {
        foreach (xfd_lines((string) $r['description']) as $text) {
            $out[] = ['text' => $text, 'label' => $label, 'url' => $url];
        }
    }

    return $out;
}

/**
 * Latest AI synthesis of each completed 1-on-1 of one leader in the quarter.
 *
 * @return list<array{synthesis:array,label:string,url:string}>
 */
function xfd_one_on_one_syntheses(int $companyId, int $leaderId, array $period): array
{
    global $wpdb;
    $p = $wpdb->prefix . 'fusion_';
    $rows = xfd_rows($wpdb->prepare(
        "SELECT c.id, o.employee_user_id, COALESCE(c.held_at, c.scheduled_at) AS at, s.synthesis
         FROM {$p}one_on_one_conversations c
         JOIN {$p}one_on_ones o ON o.id = c.one_on_one_id
         JOIN {$p}one_on_one_ai_syntheses s ON s.id = (SELECT MAX(s2.id) FROM {$p}one_on_one_ai_syntheses s2 WHERE s2.conversation_id = c.id)
         WHERE o.company_id = %d AND o.leader_user_id = %d AND c.status = 'completed'
           AND COALESCE(c.held_at, c.scheduled_at) >= %s AND COALESCE(c.held_at, c.scheduled_at) < %s
         ORDER BY at DESC",
        $companyId,
        $leaderId,
        $period['start'],
        $period['end']
    ));

    $out = [];
    foreach ($rows as $r) {
        $s = json_decode((string) $r['synthesis'], true);
        if (! is_array($s) || $s === []) {
            continue;
        }
        $out[] = [
            'synthesis' => $s,
            'label' => '1-on-1 with ' . xfd_person_name((int) $r['employee_user_id']) . ', ' . xfd_date((string) $r['at']),
            'url' => xfd_source_url('fusion_one_on_one_wizard', ['conversation_id' => (int) $r['id']]),
        ];
    }

    return $out;
}

function xfd_source_tag(string $label, string $url): string
{
    return $url !== ''
        ? '<a class="xfd-src" href="' . esc_url($url) . '">' . esc_html($label) . ' →</a>'
        : '<span class="xfd-src">' . esc_html($label) . '</span>';
}

/** @param  list<array{text:string,label:string,url:string}>  $items */
function xfd_insight_card(string $title, array $items, string $empty, int $limit = 6): string
{
    $seen = [];
    $unique = [];
    foreach ($items as $item) {
        $key = strtolower($item['text']);
        if (! isset($seen[$key])) {
            $seen[$key] = true;
            $unique[] = $item;
        }
    }

    $html = '<section class="xfd-card"><h2>' . esc_html($title) . '</h2>';
    if ($unique === []) {
        return $html . '<p class="xfd-muted">' . esc_html($empty) . '</p></section>';
    }

    $row = static fn ($i) => '<div class="xfd-insight"><p>' . esc_html($i['text']) . '</p>' . xfd_source_tag($i['label'], $i['url']) . '</div>';
    $html .= implode('', array_map($row, array_slice($unique, 0, $limit)));
    if (count($unique) > $limit) {
        $rest = array_slice($unique, $limit);
        $html .= '<details class="xfd-more"><summary>Show ' . count($rest) . ' more</summary>' . implode('', array_map($row, $rest)) . '</details>';
    }

    return $html . '</section>';
}

function xfd_executive_intelligence(int $companyId, array $period, array $arp): string
{
    $now = xfd_qbr_syntheses($companyId, $period);
    $prev = xfd_previous_period($period);
    $before = xfd_qbr_syntheses($companyId, $prev);

    $html = xfd_insight_card('Readiness summary', xfd_qbr_items($now, ['executive_summary']), 'Appears when the ' . $period['label'] . ' Quarterly Business Review has its AI synthesis.', 3);

    $html .= '<section class="xfd-card"><h2>How understanding changed</h2>';
    if ($now === [] && $before === []) {
        $html .= '<p class="xfd-muted">Appears when a Quarterly Business Review in ' . esc_html($prev['label']) . ' or ' . esc_html($period['label']) . ' has its AI synthesis.</p>';
    } else {
        $html .= '<div class="xfd-quarters">';
        foreach ([[$prev, $before, ''], [$period, $now, ' now']] as [$p, $set, $class]) {
            $html .= '<div class="xfd-quarter' . $class . '"><small>' . esc_html($p['label']) . '</small>';
            $items = xfd_qbr_items($set, ['quarterly_focus']);
            if ($items === []) {
                $html .= '<p class="xfd-muted" style="margin-top:10px">No synthesis for this quarter.</p>';
            }
            foreach (array_slice($items, 0, 5) as $item) {
                $html .= '<div class="xfd-insight"><p>' . esc_html($item['text']) . '</p>' . xfd_source_tag($item['label'], $item['url']) . '</div>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
    }
    $html .= '</section>';

    $html .= '<div class="xfd-grid2">'
        . xfd_insight_card('Risks & watch areas', array_merge(xfd_qbr_items($now, ['key_risks']), xfd_arp_items($arp, 'risk')), 'No risks recorded in the QBR or the Annual Readiness Plan yet.')
        . xfd_insight_card('Strategic opportunities', array_merge(xfd_qbr_items($now, ['organizational_opportunities']), xfd_arp_items($arp, 'opportunity')), 'No opportunities recorded in the QBR or the Annual Readiness Plan yet.')
        . xfd_insight_card('Strategic assumptions', xfd_arp_items($arp, 'assumption'), 'No assumptions recorded in the Annual Readiness Plan yet.')
        . xfd_insight_card('Recommended attention', xfd_qbr_items($now, ['recommended_areas_of_attention']), 'Appears when the ' . $period['label'] . ' QBR has its AI synthesis.')
        . '</div>';

    return $html;
}

function xfd_leadership_intelligence(int $companyId, int $leaderId, array $period, bool $showPairs): string
{
    $qbr = xfd_qbr_syntheses($companyId, $period);
    $pairs = $showPairs && $leaderId > 0 ? xfd_one_on_one_syntheses($companyId, $leaderId, $period) : [];
    $private = 'Visible to this leader only.';
    $none = 'Appears when a 1-on-1 completed in ' . $period['label'] . ' has its AI synthesis.';
    $empty = $showPairs ? $none : $private;

    return '<div class="xfd-grid2">'
        . xfd_insight_card('Current group understanding', xfd_qbr_items($qbr, ['executive_summary']), 'Appears when the ' . $period['label'] . ' Quarterly Business Review has its AI synthesis.', 3)
        . xfd_insight_card('Emerging patterns & tensions', xfd_qbr_items($pairs, ['emerging_risks']), $empty)
        . xfd_insight_card('Development intelligence', xfd_qbr_items($pairs, ['development_summary', 'emerging_opportunities']), $empty)
        . xfd_insight_card('Recommended leadership attention', xfd_qbr_items($pairs, ['recommended_follow_up', 'suggested_coaching_topics']), $empty)
        . '</div>'
        . xfd_insight_card('Recent organizational learning', xfd_qbr_items($qbr, ['organizational_strengths', 'organizational_opportunities']), 'Appears when the ' . $period['label'] . ' Quarterly Business Review has its AI synthesis.');
}
