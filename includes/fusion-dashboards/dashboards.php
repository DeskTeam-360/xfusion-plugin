<?php
/**
 * [fusion_executive_dashboard] and [fusion_leadership_dashboard].
 *
 * Everything shown is read from what the system already records: counts and statuses, plus the AI
 * syntheses already stored by the QBR and 1-on-1 wizards (see intelligence.php). Nothing is
 * generated on page load and no sample text is shown.
 *
 * Who sees what:
 *   - Executive: WordPress administrators, and people whose user_role is Company Admin or Super Admin,
 *     for the company they are in now. Only WordPress administrators can pick another company.
 *   - Leadership: the same people (they can pick any leader of the company), and anyone who leads a
 *     1-on-1 pair in their company (they see their own pairs only).
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/data.php';
require_once __DIR__ . '/intelligence.php';

function xfd_paths(): array
{
    return ['/executive-dashboard/', '/leadership-dashboard/'];
}

// With company subdomains on, the dashboards are company pages: they stay on <company>.<base>, and
// the main domain sends people who have a company there, same path and query (administrators exempt).
add_filter('xfusion_tenant_page_allowed', static function ($allowed, $url = '') {
    $path = trailingslashit('/' . ltrim((string) wp_parse_url((string) $url, PHP_URL_PATH), '/'));

    return $allowed || in_array($path, xfd_paths(), true);
}, 10, 2);

/** The company subdomain label this person must use for the dashboards, '' when no such rule applies. */
function xfd_required_slug(int $companyId): string
{
    if (! function_exists('xfusion_tenant_enabled') || ! xfusion_tenant_enabled()
        || ! function_exists('xfusion_sso_ready') || ! xfusion_sso_ready()
        || ! function_exists('xfusion_company_slug_by_id') || current_user_can('manage_options')) {
        return '';
    }
    $slug = (string) xfusion_company_slug_by_id($companyId);

    return $slug !== '' && xfusion_tenant_label_valid($slug) ? $slug : '';
}

// Someone signed in on another company's subdomain is sent to their own.
add_action('template_redirect', static function (): void {
    if (! is_user_logged_in() || ! function_exists('xfusion_current_company_id')) {
        return;
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if (! in_array(trailingslashit((string) wp_parse_url($uri, PHP_URL_PATH)), xfd_paths(), true)) {
        return;
    }
    $slug = xfd_required_slug((int) xfusion_current_company_id(get_current_user_id()));
    if ($slug === '' || ! xfusion_tenant_on_company_host() || xfusion_tenant_slug_from_host() === $slug) {
        return;
    }
    wp_safe_redirect(xfusion_tenant_url($slug, $uri));
    exit;
}, 1);

/**
 * @return array{error:string}|array{user:int,admin:bool,executive:bool,company:int,company_name:string,period:array}
 */
function xfd_context(): array
{
    global $wpdb;

    $uid = (int) get_current_user_id();
    if ($uid < 1) {
        return ['error' => 'Please sign in to see this dashboard.'];
    }

    $admin = current_user_can('manage_options');
    $role = trim((string) get_user_meta($uid, 'user_role', true));
    $executive = $admin || in_array($role, ['Company Admin', 'Super Admin'], true);

    $company = function_exists('xfusion_current_company_id') ? (int) xfusion_current_company_id($uid) : (int) get_user_meta($uid, 'company', true);
    if ($admin && isset($_GET['xfd_company'])) {
        $company = absint($_GET['xfd_company']);
    } elseif ($admin && function_exists('xfusion_tenant_on_company_host') && xfusion_tenant_on_company_host()) {
        // An administrator on a company's subdomain starts on that company.
        $hostCompany = xfusion_company_by_slug(xfusion_tenant_slug_from_host());
        $company = $hostCompany !== null ? (int) $hostCompany['id'] : $company;
    }
    if ($company < 1) {
        return ['error' => 'Your account is not linked to an organization yet.'];
    }

    $slug = xfd_required_slug($company);
    if ($slug !== '' && xfusion_tenant_slug_from_host() !== $slug) {
        return ['error' => "This dashboard is available on your organization's address: " . xfusion_tenant_url($slug, '/')];
    }

    $name = $wpdb->get_var($wpdb->prepare("SELECT title FROM {$wpdb->prefix}companies WHERE id = %d", $company));
    if ($name === null) {
        return ['error' => 'This organization could not be found.'];
    }

    $period = xfd_current_period();
    $asked = isset($_GET['xfd_period']) ? sanitize_text_field(wp_unslash($_GET['xfd_period'])) : '';
    if (preg_match('/^(20\d{2})-Q([1-4])$/', $asked, $m)) {
        $period = xfd_period((int) $m[1], (int) $m[2]);
    }

    return [
        'user' => $uid,
        'admin' => $admin,
        'executive' => $executive,
        'company' => $company,
        'company_name' => (string) $name,
        'period' => $period,
    ];
}

function xfd_person_name(int $userId): string
{
    $u = $userId > 0 ? get_userdata($userId) : false;
    if (! $u) {
        return 'Former user';
    }
    $full = trim($u->first_name . ' ' . $u->last_name);

    return $full !== '' ? $full : (string) $u->display_name;
}

function xfd_date(?string $value): string
{
    $t = $value ? strtotime($value) : false;

    return $t ? gmdate('M j, Y', $t) : '—';
}

function xfd_status_label(string $status): string
{
    return [
        'not_started' => 'Not started',
        'open' => 'Open',
        'in_progress' => 'In progress',
        'done' => 'Completed',
        'at_risk' => 'At risk',
    ][$status] ?? ucfirst(str_replace('_', ' ', $status));
}

function xfd_message(string $text): string
{
    return xfd_styles() . '<div class="xfd"><div class="xfd-card xfd-empty">' . esc_html($text) . '</div></div>';
}

function xfd_no_cache(): void
{
    if (! defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    do_action('litespeed_control_set_nocache', 'fusion dashboard');
}

function xfd_header(array $ctx, string $title, string $subtitle, string $extraSelects = ''): string
{
    global $wpdb;

    $html = '<div class="xfd-hero"><div><h1>' . esc_html($title) . '</h1><p>' . esc_html($subtitle) . '</p></div>';
    $html .= '<form class="xfd-controls" method="get">';
    if ($ctx['admin']) {
        $html .= '<select name="xfd_company" onchange="if(this.form.xfd_leader){this.form.xfd_leader.value=\'\'}this.form.submit()">';
        foreach (xfd_rows("SELECT id, title FROM {$wpdb->prefix}companies ORDER BY title ASC") as $c) {
            $html .= '<option value="' . (int) $c['id'] . '"' . selected((int) $c['id'], $ctx['company'], false) . '>' . esc_html($c['title']) . '</option>';
        }
        $html .= '</select>';
    } else {
        $html .= '<span class="xfd-org">' . esc_html($ctx['company_name']) . '</span>';
    }
    $html .= $extraSelects;
    $html .= '<select name="xfd_period" onchange="this.form.submit()">';
    $options = xfd_period_options();
    if (! in_array($ctx['period']['key'], array_column($options, 'key'), true)) {
        $options[] = $ctx['period'];
    }
    foreach ($options as $p) {
        $html .= '<option value="' . esc_attr($p['key']) . '"' . selected($p['key'], $ctx['period']['key'], false) . '>' . esc_html($p['label']) . '</option>';
    }

    return $html . '</select></form></div>';
}

function xfd_metric(string $label, string $value, string $note): string
{
    return '<div class="xfd-metric"><b>' . esc_html($label) . '</b><strong>' . esc_html($value) . '</strong><small>' . esc_html($note) . '</small></div>';
}

function xfd_priorities_card(array $arp): string
{
    $html = '<section class="xfd-card"><h2>Strategic priorities</h2>';
    if ($arp['arp'] === null) {
        return $html . '<p class="xfd-muted">No Annual Readiness Plan has been created for this organization yet.</p></section>';
    }

    $html .= '<p class="xfd-muted">From the ' . (int) $arp['arp']['year'] . ' Annual Readiness Plan'
        . ($arp['arp']['status'] === 'draft' ? ' <span class="xfd-pill warn">Draft, not published</span>' : '') . '</p>';
    if ($arp['priorities'] === []) {
        return $html . '<p class="xfd-muted">This plan has no strategic priorities yet.</p></section>';
    }

    foreach ($arp['priorities'] as $i => $pr) {
        $tone = $pr['status'] === 'at_risk' ? ' risk' : ($pr['status'] === 'done' ? '' : ' flat');
        $html .= '<div class="xfd-priority"><span class="xfd-num">' . ($i + 1) . '</span><div><b>' . esc_html((string) $pr['title']) . '</b>';
        if (trim((string) $pr['description']) !== '') {
            $html .= '<small>' . esc_html(wp_trim_words(wp_strip_all_tags((string) $pr['description']), 32)) . '</small>';
        }
        if (! empty($pr['target_date'])) {
            $html .= '<small>Target: ' . esc_html(xfd_date((string) $pr['target_date'])) . '</small>';
        }
        $html .= '</div><span class="xfd-status' . $tone . '">' . esc_html(xfd_status_label((string) $pr['status'])) . '</span></div>';
    }

    return $html . '</section>';
}

function xfd_capabilities_card(array $caps, array $period): string
{
    $html = '<section class="xfd-card"><h2>COR capability</h2><p class="xfd-muted">Course scoring at the end of '
        . esc_html($period['label']) . ', compared with the end of ' . esc_html(xfd_previous_period($period)['label']) . '. Organization-wide.</p>';
    foreach ($caps as $c) {
        $html .= '<div class="xfd-cap"><b>' . esc_html($c['name']) . '</b><span class="xfd-move ' . esc_attr($c['tone']) . '">' . esc_html($c['label']) . '</span>'
            . '<small>' . ($c['people'] > 0 ? (int) $c['people'] . ' ' . ($c['people'] === 1 ? 'person' : 'people') . ' with answers' : '') . '</small></div>';
    }

    return $html . '</section>';
}

/** @return array{done:int,total:int} */
function xfd_completion(array $commitments): array
{
    $done = count(array_filter($commitments, static fn ($k) => $k['status'] === 'done'));

    return ['done' => $done, 'total' => count($commitments)];
}

function xfd_executive_shortcode(): string
{
    xfd_no_cache();
    $ctx = xfd_context();
    if (isset($ctx['error'])) {
        return xfd_message($ctx['error']);
    }
    if (! $ctx['executive']) {
        return xfd_message('The Executive Dashboard is available to organization administrators.');
    }

    $company = $ctx['company'];
    $period = $ctx['period'];
    $prev = xfd_previous_period($period);

    $arp = xfd_arp($company, $period['year']);
    $conversations = xfd_conversations($company);
    $now = xfd_quarter_facts($company, $period, $conversations);
    $before = xfd_quarter_facts($company, $prev, $conversations);
    $commitments = xfd_completion(array_merge(
        xfd_one_on_one_commitments($company, $period['end']),
        xfd_qbr_commitments($company, $period)
    ));
    $priorities = xfd_completion($arp['priorities']);

    $html = xfd_styles() . '<div class="xfd">';
    $html .= xfd_header($ctx, 'Executive Dashboard', 'Organizational Readiness & Strategic Intelligence');

    $html .= '<section class="xfd-card xfd-metrics">'
        . xfd_metric('Strategic priorities', $priorities['total'] ? $priorities['done'] . ' / ' . $priorities['total'] : '—', $priorities['total'] ? 'completed' : 'none recorded')
        . xfd_metric('Commitment execution', $commitments['total'] ? $commitments['done'] . ' / ' . $commitments['total'] : '—', $commitments['total'] ? 'completed, through ' . $period['label'] : 'none recorded')
        . xfd_metric('Alignment cycles', (string) $now['one_on_ones'], '1-on-1s completed in ' . $period['label'])
        . xfd_metric('Evidence', number_format_i18n($now['entries']), 'activities by ' . $now['people'] . ' ' . ($now['people'] === 1 ? 'person' : 'people') . ' in ' . $period['label'])
        . '</section>';

    $html .= '<div class="xfd-grid2"><section class="xfd-card"><h2>' . esc_html($prev['label'] . ' → ' . $period['label']) . '</h2><div class="xfd-quarters">';
    foreach ([[$prev, $before, ''], [$period, $now, ' now']] as [$p, $f, $class]) {
        $html .= '<div class="xfd-quarter' . $class . '"><small>' . esc_html($p['label']) . '</small><ul>'
            . '<li><b>' . (int) $f['one_on_ones'] . '</b> 1-on-1s completed</li>'
            . '<li><b>' . (int) $f['qbrs'] . '</b> quarterly business reviews</li>'
            . '<li><b>' . (int) $f['decisions'] . '</b> QBR decisions recorded</li>'
            . '<li><b>' . esc_html(number_format_i18n($f['entries'])) . '</b> activities submitted</li>'
            . '<li><b>' . (int) $f['people'] . '</b> people active</li>'
            . '</ul></div>';
    }
    $html .= '</div></section>' . xfd_priorities_card($arp) . '</div>';

    $html .= '<div class="xfd-grid2">' . xfd_capabilities_card(xfd_capabilities($company, $period), $period);
    $html .= '<section class="xfd-card"><h2>Executive decisions</h2><p class="xfd-muted">Recorded in the ' . esc_html($period['label']) . ' Quarterly Business Review.</p>';
    $decisions = xfd_qbr_decisions($company, $period);
    if ($decisions === []) {
        $html .= '<p class="xfd-muted">No decisions recorded for this quarter.</p>';
    }
    foreach ($decisions as $d) {
        $meta = array_filter([
            trim((string) $d['owner_name']) !== '' ? 'Owner: ' . $d['owner_name'] : '',
            ! empty($d['target_date']) ? 'Target: ' . xfd_date((string) $d['target_date']) : '',
        ]);
        $html .= '<div class="xfd-decision"><b>' . esc_html((string) $d['decision']) . '</b>'
            . (trim((string) $d['next_step']) !== '' ? '<small>Next: ' . esc_html((string) $d['next_step']) . '</small>' : '')
            . ($meta !== [] ? '<small>' . esc_html(implode(' · ', $meta)) . '</small>' : '')
            . '<small>' . xfd_source_tag($period['label'] . ' QBR', xfd_source_url('fusion_qbr_wizard', ['qbr_id' => (int) $d['qbr_id']])) . '</small></div>';
    }
    $html .= '</section></div>';

    $html .= xfd_executive_intelligence($company, $period, $arp);

    return $html . '</div>';
}

function xfd_leadership_shortcode(): string
{
    xfd_no_cache();
    $ctx = xfd_context();
    if (isset($ctx['error'])) {
        return xfd_message($ctx['error']);
    }

    $company = $ctx['company'];
    $period = $ctx['period'];

    $all = xfd_conversations($company);
    $leaders = array_values(array_unique(array_map(static fn ($c) => (int) $c['leader_user_id'], $all)));

    if ($ctx['executive']) {
        $leader = isset($_GET['xfd_leader']) ? absint($_GET['xfd_leader']) : 0;
        if (! in_array($leader, $leaders, true)) {
            $leader = in_array($ctx['user'], $leaders, true) ? $ctx['user'] : ($leaders[0] ?? 0);
        }
    } elseif (in_array($ctx['user'], $leaders, true)) {
        $leader = $ctx['user'];
    } else {
        return xfd_message('The Leadership Dashboard is available to people who lead 1-on-1s in this organization.');
    }

    $select = '';
    if ($ctx['executive'] && count($leaders) > 1) {
        $select = '<select name="xfd_leader" onchange="this.form.submit()">';
        foreach ($leaders as $id) {
            $select .= '<option value="' . $id . '"' . selected($id, $leader, false) . '>' . esc_html(xfd_person_name($id)) . '</option>';
        }
        $select .= '</select>';
    }

    $arp = xfd_arp($company, $period['year']);
    $mine = $leader > 0 ? array_values(array_filter($all, static fn ($c) => (int) $c['leader_user_id'] === $leader)) : [];
    $commitments = $leader > 0 ? xfd_one_on_one_commitments($company, $period['end'], $leader) : [];
    $completion = xfd_completion($commitments);
    // Commitment titles belong to the pair's conversations: an organization administrator looking at
    // somebody else's dashboard gets the counts only (until the client decides otherwise).
    $showTitles = $ctx['admin'] || $leader === $ctx['user'];

    $people = [];
    foreach ($mine as $c) {
        $id = (int) $c['employee_user_id'];
        $people[$id] ??= ['in_period' => 0, 'last' => null];
        if ($c['status'] !== 'completed' || $c['at'] === null || $c['at'] >= $period['end']) {
            continue;
        }
        if ($c['at'] >= $period['start']) {
            $people[$id]['in_period']++;
        }
        if ($people[$id]['last'] === null || $c['at'] > $people[$id]['last']) {
            $people[$id]['last'] = $c['at'];
        }
    }
    $cycles = array_sum(array_column($people, 'in_period'));

    $today = gmdate('Y-m-d');
    $open = array_values(array_filter($commitments, static fn ($k) => $k['status'] !== 'done'));
    $attention = [];
    foreach ($open as $k) {
        if ($showTitles && ! empty($k['due_date']) && substr((string) $k['due_date'], 0, 10) < $today) {
            $attention[] = ['Overdue commitment', (string) $k['title'], 'Due ' . xfd_date((string) $k['due_date'])];
        }
    }
    foreach ($arp['priorities'] as $pr) {
        if ($pr['status'] === 'at_risk') {
            $attention[] = ['Priority at risk', (string) $pr['title'], 'Marked at risk in the Annual Readiness Plan'];
        }
    }
    foreach ($people as $id => $p) {
        if ($p['in_period'] === 0) {
            $attention[] = ['No alignment cycle', xfd_person_name($id), 'No completed 1-on-1 in ' . $period['label']];
        }
    }

    $name = $leader > 0 ? xfd_person_name($leader) : '';
    $html = xfd_styles() . '<div class="xfd">';
    $html .= xfd_header($ctx, 'Leadership Dashboard', 'Organizational Readiness Intelligence' . ($name !== '' ? ' · ' . $name : ''), $select);

    $html .= '<section class="xfd-card xfd-metrics">'
        . xfd_metric('Alignment cycles', (string) $cycles, '1-on-1s completed in ' . $period['label'])
        . xfd_metric('Commitment completion', $completion['total'] ? $completion['done'] . ' / ' . $completion['total'] : '—', $completion['total'] ? 'completed, through ' . $period['label'] : 'none recorded')
        . xfd_metric('Open commitments', (string) count($open), 'from these 1-on-1s')
        . xfd_metric('People', (string) count($people), 'in 1-on-1s with this leader')
        . '</section>';

    $html .= '<section class="xfd-card"><h2>What requires your attention</h2>';
    if ($attention === []) {
        $html .= '<p class="xfd-muted">Nothing is overdue, at risk or missing a 1-on-1 this quarter.</p>';
    } else {
        $html .= '<div class="xfd-attention">';
        foreach (array_slice($attention, 0, 6) as [$tag, $title, $note]) {
            $html .= '<div><small>' . esc_html($tag) . '</small><b>' . esc_html($title) . '</b><span>' . esc_html($note) . '</span></div>';
        }
        $html .= '</div>';
        if (count($attention) > 6) {
            $html .= '<p class="xfd-muted">And ' . (count($attention) - 6) . ' more.</p>';
        }
    }
    $html .= '</section>';

    $html .= '<div class="xfd-grid2"><section class="xfd-card"><h2>Alignment cycles</h2>';
    if ($people === []) {
        $html .= '<p class="xfd-muted">No 1-on-1s have been set up for this leader yet.</p>';
    } else {
        $html .= '<table class="xfd-table"><thead><tr><th>Person</th><th>' . esc_html($period['label']) . '</th><th>Last completed</th></tr></thead><tbody>';
        foreach ($people as $id => $p) {
            $html .= '<tr><td>' . esc_html(xfd_person_name($id)) . '</td><td>' . (int) $p['in_period'] . '</td><td>' . esc_html(xfd_date($p['last'])) . '</td></tr>';
        }
        $html .= '</tbody></table>';
    }
    $html .= '</section><section class="xfd-card"><h2>Commitments</h2>';
    if ($commitments === []) {
        $html .= '<p class="xfd-muted">No commitments recorded in these 1-on-1s yet.</p>';
    } elseif (! $showTitles) {
        $html .= '<p class="xfd-muted">' . (int) $completion['done'] . ' of ' . (int) $completion['total'] . ' completed. Commitment details are visible to this leader only.</p>';
    } else {
        $done = array_values(array_filter($commitments, static fn ($k) => $k['status'] === 'done'));
        $html .= '<div class="xfd-scroll">';
        foreach (array_merge($open, $done) as $k) {
            $owner = (int) $k['owner_user_id'] > 0 ? xfd_person_name((int) $k['owner_user_id']) : '';
            $sub = implode(' · ', array_filter([$owner, ! empty($k['due_date']) ? 'Due ' . xfd_date((string) $k['due_date']) : '']));
            $html .= '<div class="xfd-commit"><div><b>' . esc_html((string) $k['title']) . '</b>' . ($sub !== '' ? '<small>' . esc_html($sub) . '</small>' : '') . '</div>'
                . '<span class="xfd-status' . ($k['status'] === 'done' ? '' : ' flat') . '">' . esc_html(xfd_status_label((string) $k['status'])) . '</span></div>';
        }
        $html .= '</div>';
    }
    $html .= '</section></div>';

    $html .= '<div class="xfd-grid2">' . xfd_priorities_card($arp) . xfd_capabilities_card(xfd_capabilities($company, $period), $period) . '</div>';

    $html .= xfd_leadership_intelligence($company, $leader, $period, $showTitles);

    return $html . '</div>';
}

add_shortcode('fusion_executive_dashboard', 'xfd_executive_shortcode');
add_shortcode('fusion_leadership_dashboard', 'xfd_leadership_shortcode');

function xfd_styles(): string
{
    static $printed = false;
    if ($printed) {
        return '';
    }
    $printed = true;

    return <<<'CSS'
<style>
.xfd{--navy:#0b2d62;--green:#73ad35;--green2:#3f7d17;--line:#dbe3eb;--muted:#667589;max-width:1370px;margin:0 auto;padding:18px 16px 34px;color:#122b55;font-size:14px;line-height:1.45;text-align:left}
.xfd *{box-sizing:border-box}
.xfd .xfd-hero{background:linear-gradient(105deg,#071f50 0%,#0b326b 55%,#0c5d4e 100%);color:#fff;padding:24px 28px;border-radius:10px;display:flex;gap:16px;flex-wrap:wrap;justify-content:space-between;align-items:center;margin-bottom:18px}
.xfd .xfd-hero h1{font-size:26px;line-height:1.2;margin:0 0 5px;color:#fff;letter-spacing:.3px;text-transform:uppercase}
.xfd .xfd-hero p{margin:0;color:#dce7f3;font-size:15px}
.xfd .xfd-controls{display:flex;gap:10px;flex-wrap:wrap;margin:0}
.xfd .xfd-controls select,.xfd .xfd-controls .xfd-org{width:auto;max-width:100%;border:1px solid rgba(255,255,255,.38);border-radius:6px;padding:10px 14px;background:#0a2a5c;color:#fff;font-weight:700;font-size:13px;height:auto}
.xfd .xfd-card{background:#fff;border:1px solid var(--line);border-radius:8px;padding:20px;margin-bottom:18px;min-width:0}
.xfd .xfd-card h2{font-size:16px;line-height:1.3;font-weight:800;letter-spacing:.3px;text-transform:uppercase;color:var(--navy);margin:0 0 10px}
.xfd .xfd-muted{color:var(--muted);font-size:13px;margin:0 0 12px}
.xfd .xfd-empty{text-align:center;padding:40px 20px;color:var(--muted)}
.xfd .xfd-grid2{display:grid;grid-template-columns:1fr 1fr;gap:0 18px}
.xfd .xfd-metrics{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;background:linear-gradient(90deg,#f7fcf7,#f1f8f5);border-color:#b9d7c0}
.xfd .xfd-metric{background:#fff;border:1px solid #dce6e1;border-radius:8px;text-align:center;padding:15px 8px}
.xfd .xfd-metric b{display:block;font-size:12px}
.xfd .xfd-metric strong{display:block;font-size:26px;color:var(--navy);margin:6px 0 2px}
.xfd .xfd-metric small{display:block;font-size:11px;color:var(--green2)}
.xfd .xfd-quarters{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.xfd .xfd-quarter{border:1px solid var(--line);border-radius:7px;padding:14px;background:#f8f9fb}
.xfd .xfd-quarter.now{background:#f4faf2;border-color:#b8d7a8}
.xfd .xfd-quarter>small{font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase}
.xfd .xfd-quarter ul{list-style:none;margin:10px 0 0;padding:0;display:grid;gap:7px}
.xfd .xfd-quarter li{margin:0;font-size:12px;color:#53647d}
.xfd .xfd-quarter li b{display:inline-block;min-width:30px;font-size:16px;color:var(--navy)}
.xfd .xfd-priority{display:grid;grid-template-columns:30px 1fr auto;gap:12px;align-items:center;padding:12px 0;border-top:1px solid #e4e9ef}
.xfd .xfd-num{width:28px;height:28px;border-radius:50%;display:grid;place-items:center;color:#fff;background:var(--navy);font-weight:800}
.xfd .xfd-priority b,.xfd .xfd-commit b,.xfd .xfd-decision b{display:block;font-size:13px;color:var(--navy)}
.xfd .xfd-priority small,.xfd .xfd-commit small,.xfd .xfd-decision small{display:block;font-size:11px;color:var(--muted);margin-top:3px}
.xfd .xfd-status{font-size:11px;color:#2d7b28;background:#edf7e9;border-radius:5px;padding:6px 9px;font-weight:800;white-space:nowrap}
.xfd .xfd-status.flat{color:#51627a;background:#eef2f7}
.xfd .xfd-status.risk{color:#a12d2d;background:#fdeceb}
.xfd .xfd-pill{display:inline-block;font-size:10px;font-weight:800;padding:3px 8px;border-radius:12px;background:#eef7ea;color:#347b2d;text-transform:none;letter-spacing:0;vertical-align:middle}
.xfd .xfd-pill.warn{background:#fff4e1;color:#946000}
.xfd .xfd-cap{display:grid;grid-template-columns:125px 140px 1fr;gap:10px;align-items:center;padding:11px 0;border-top:1px solid #e4e9ef}
.xfd .xfd-cap small{font-size:11px;color:var(--muted)}
.xfd .xfd-move{font-weight:800;font-size:13px}
.xfd .xfd-move.up{color:#27812f}.xfd .xfd-move.flat{color:#8a6410}.xfd .xfd-move.down{color:#b83a3a}.xfd .xfd-move.none{color:#97a3b3;font-weight:400}
.xfd .xfd-decision{border:1px solid var(--line);border-left:4px solid var(--green);border-radius:6px;padding:12px;margin-top:10px}
.xfd .xfd-attention{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}
.xfd .xfd-attention>div{border:1px solid var(--line);border-radius:6px;padding:14px}
.xfd .xfd-attention small{display:block;font-size:10px;font-weight:800;text-transform:uppercase;color:#c2483f;letter-spacing:.6px}
.xfd .xfd-attention b{display:block;margin:7px 0 5px;font-size:14px;color:var(--navy)}
.xfd .xfd-attention span{display:block;font-size:12px;color:var(--muted)}
.xfd .xfd-table{width:100%;border-collapse:collapse;margin:0;border:0}
.xfd .xfd-table th,.xfd .xfd-table td{text-align:left;padding:9px 6px;border:0;border-top:1px solid #e4e9ef;font-size:13px;background:none}
.xfd .xfd-table th{font-size:11px;text-transform:uppercase;color:var(--muted);border-top:0}
.xfd .xfd-scroll{max-height:390px;overflow-y:auto}
.xfd .xfd-commit{display:flex;justify-content:space-between;gap:10px;align-items:center;padding:10px 0;border-top:1px solid #e4e9ef}
.xfd .xfd-insight{padding:11px 0;border-top:1px solid #e4e9ef}
.xfd .xfd-insight p{margin:0 0 5px;font-size:13px;color:#243a5e}
.xfd .xfd-src{display:inline-block;font-size:11px;font-weight:700;color:var(--green2);text-decoration:none}
.xfd a.xfd-src:hover{text-decoration:underline}
.xfd .xfd-more summary{cursor:pointer;font-size:12px;font-weight:700;color:var(--navy);padding-top:8px}
@media(max-width:1000px){.xfd .xfd-grid2,.xfd .xfd-attention{grid-template-columns:1fr}.xfd .xfd-metrics{grid-template-columns:1fr 1fr}}
@media(max-width:560px){.xfd .xfd-quarters{grid-template-columns:1fr}.xfd .xfd-cap{grid-template-columns:1fr auto}}
</style>
CSS;
}
