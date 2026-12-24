<?php
/**
 * Markup of the two dashboards. The layout follows the client's mockups; the stylesheets
 * (executive.css, leadership.css) are the mockups' own CSS, scoped.
 *
 * Every section shows recorded data when there is some, and otherwise "—" or what it is still
 * waiting for. The mockup's sample content is off; it can be switched on for one company with
 * add_filter('xfd_demo_company_id', fn () => 25).
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

function xfd_is_demo(int $companyId): bool
{
    return $companyId === (int) apply_filters('xfd_demo_company_id', 0);
}

function xfd_styles(string $kind = 'executive'): string
{
    static $printed = [];
    if (isset($printed[$kind])) {
        return '';
    }
    $printed[$kind] = true;

    return '<!-- xfusion-dashboards build 2026-12-16.7 --><style>' . (string) file_get_contents(__DIR__ . '/' . $kind . '.css')
        . 'body .page-header,body .entry-header,body .entry-title{display:none}body{overflow-x:hidden}</style>';
}

function xfd_message(string $text): string
{
    return xfd_styles() . '<div class="xfd-exec"><div class="xd-page"><div class="xd-wrap"><div class="xd-card" style="text-align:center;padding:40px">'
        . esc_html($text) . '</div></div></div></div>';
}

function xfd_no_cache(): void
{
    if (! defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    do_action('litespeed_control_set_nocache', 'fusion dashboard');
}

/**
 * onchange of a dashboard select: open this page with that value in the URL. Does not rely on a
 * surrounding <form>, which page builders may wrap or strip.
 *
 * @param  list<string>  $drop  parameters that no longer apply after the change
 */
function xfd_go(array $drop = []): string
{
    // window.URL: inside an inline handler a bare URL is document.URL, a string.
    $js = 'var u=new window.URL(window.location.href);';
    foreach ($drop as $key) {
        $js .= "u.searchParams.delete('" . $key . "');";
    }

    return $js . 'u.searchParams.set(this.name,this.value);window.location.assign(u.toString());';
}

/** Company and quarter selects (the company one only for administrators). */
function xfd_selects(array $ctx, string $class): string
{
    global $wpdb;

    $html = '';
    if ($ctx['picker']) {
        $tenant = function_exists('xfusion_tenant_enabled') && xfusion_tenant_enabled()
            && function_exists('xfusion_tenant_url') && function_exists('xfusion_tenant_label_valid');
        $path = trailingslashit('/' . ltrim((string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/'));
        if (! in_array($path, xfd_paths(), true)) {
            $path = '/executive-dashboard/';
        }
        $onchange = $tenant
            ? "var o=this.options[this.selectedIndex];if(o.getAttribute('data-url')){window.location.assign(o.getAttribute('data-url'));}"
            : xfd_go(['xfd_leader', 'xfd_period']);
        $html .= '<select class="' . $class . '" name="xfd_company" onchange="' . $onchange . '">';
        $sql = $tenant
            ? "SELECT id, title, slug FROM {$wpdb->prefix}companies ORDER BY title ASC"
            : "SELECT id, title FROM {$wpdb->prefix}companies ORDER BY title ASC";
        foreach (xfd_rows($sql) as $c) {
            $url = '';
            if ($tenant) {
                $slug = (string) ($c['slug'] ?? '');
                if ($slug !== '' && xfusion_tenant_label_valid($slug)) {
                    $url = xfusion_tenant_url($slug, $path);
                }
            }
            $html .= '<option value="' . (int) $c['id'] . '"'
                . ($url !== '' ? ' data-url="' . esc_attr($url) . '"' : '')
                . selected((int) $c['id'], $ctx['company'], false) . '>' . esc_html($c['title']) . '</option>';
        }
        $html .= '</select>';
    }

    $options = xfd_period_options($ctx['company']);
    $html .= '<select class="' . $class . '" name="xfd_period" onchange="' . xfd_go() . '">';
    foreach ($options as $p) {
        $html .= '<option value="' . esc_attr($p['key']) . '"' . selected($p['key'], $ctx['period']['key'], false) . '>' . esc_html($p['label']) . '</option>';
    }

    return $html . '</select>';
}

/** A link styled as the mockup's link or button; plain text styling when there is nowhere to go. */
function xfd_link(string $class, string $label, string $url): string
{
    return '<a class="' . $class . '"' . ($url !== '' ? ' href="' . esc_url($url) . '"' : '') . '>' . esc_html($label) . '</a>';
}

/**
 * A summary paragraph as the mockup shows it: first sentence as the headline, the rest as the text below.
 *
 * @return array{0:string,1:string}
 */
function xfd_split_summary(string $text): array
{
    $parts = preg_split('/(?<=[.!?])\s+(?=\p{Lu})/u', trim($text), 2);

    return [$parts[0] ?? '', $parts[1] ?? ''];
}

/** @return array{done:int,total:int} */
function xfd_completion(array $commitments): array
{
    $done = count(array_filter($commitments, static fn ($k) => $k['status'] === 'done'));

    return ['done' => $done, 'total' => count($commitments)];
}

function xfd_progress(string $status): int
{
    return ['done' => 100, 'in_progress' => 50, 'at_risk' => 35][$status] ?? 5;
}

function xfd_empty(string $text): string
{
    return '<p style="font-size:12px;color:#8491a3;margin:8px 0">' . esc_html($text) . '</p>';
}

/** @param  list<array{text:string,label:string,url:string}>  $items */
function xfd_signals(array $items, string $icon, string $class): string
{
    $html = '';
    foreach (array_slice($items, 0, 4) as $i) {
        $html .= '<div class="xd-signal' . $class . '"><div class="xd-sigicon">' . $icon . '</div><div><b>' . esc_html($i['text']) . '</b><p>' . xfd_source_tag($i['label'], $i['url']) . '</p></div></div>';
    }

    return $html;
}

function xfd_sample_signals(array $rows, string $icon, string $class): string
{
    $html = '';
    foreach ($rows as [$title, $pill, $text]) {
        $html .= '<div class="xd-signal' . $class . '"><div class="xd-sigicon">' . $icon . '</div><div><b>' . $title . ($pill !== '' ? ' <span class="xd-pill">' . $pill . '</span>' : '') . '</b><p>' . $text . '</p></div></div>';
    }

    return $html;
}

function xfd_executive_shortcode(): string
{
    xfd_no_cache();
    $ctx = xfd_context('/executive-dashboard/');
    if (isset($ctx['error'])) {
        return xfd_message($ctx['error']);
    }
    if (empty($ctx['executive'])) {
        return xfd_message('The Executive Dashboard is not available for your sub-role.');
    }

    $company = $ctx['company'];
    $period = $ctx['period'];
    $prev = xfd_previous_period($period);
    $demo = xfd_is_demo($company);

    $arp = xfd_arp($company, $period['year']);
    $conversations = xfd_conversations($company);
    $now = xfd_quarter_facts($company, $period, $conversations);
    $before = xfd_quarter_facts($company, $prev, $conversations);
    $done = xfd_completion(array_merge(xfd_one_on_one_commitments($company, $period['end']), xfd_qbr_commitments($company, $period)));
    $caps = xfd_capabilities($company, $period);
    $byCap = array_column($caps, null, 'name');
    $qbr = xfd_qbr_syntheses($company, $period);
    $summary = xfd_qbr_items($qbr, ['executive_summary']);
    $arpUrl = $arp['arp'] !== null ? xfd_source_url('fusion_arp_wizard', ['arp_id' => (int) $arp['arp']['id']]) : xfd_source_url('fusion_arp_wizard', []);
    $qbrUrl = $qbr !== [] ? $qbr[0]['url'] : xfd_source_url('fusion_qbr_wizard', []);

    $capText = static function (string $name, string $sample) use ($byCap, $demo): string {
        if ($byCap[$name]['tone'] !== 'none') {
            return esc_html(trim(str_replace(['↗', '↘', '→'], '', $byCap[$name]['label'])));
        }

        return $demo ? $sample : 'Still waiting for course scoring';
    };

    $arrow = static fn (string $name): string => ['down' => '↘', 'flat' => '→'][$byCap[$name]['tone']] ?? '↗';

    $h = xfd_styles('executive') . '<div class="xfd-exec">';
    $h .= '<section class="xd-hero"><div><h1>EXECUTIVE DASHBOARD</h1><p>Organizational Readiness &amp; Strategic Intelligence</p></div>'
        . '<form class="xd-controls" method="get">' . xfd_selects($ctx, 'xd-ctl xd-select')
        . '<a class="xd-refresh" href="" onclick="location.reload();return false;">↻ &nbsp; REFRESH INTELLIGENCE</a>'
        . '<div class="xd-updated">Last updated<br>' . esc_html(wp_date('M j, Y  g:i A')) . '</div></form></section>';
    $h .= '<main class="xd-page"><div class="xd-wrap">';

    // Organizational readiness.
    if ($summary !== []) {
        [$big, $rest] = xfd_split_summary($summary[0]['text']);
        $desc = ($rest !== '' ? esc_html($rest) . '<br><br>' : '') . xfd_source_tag($summary[0]['label'], $summary[0]['url']);
    } elseif ($demo) {
        $big = 'Organizational Readiness is strengthening as strategic clarity converts into repeatable execution.';
        $desc = 'Q4 evidence challenged original assumptions and produced a clearer definition of member value. The organization is increasingly converting strategic intent into evidence, learning, and revised operating decisions.';
    } else {
        $big = '—';
        $desc = 'Still waiting for the AI synthesis from the ' . esc_html($period['label']) . ' Quarterly Business Review.';
    }
    $h .= '<section class="xd-card xd-readiness"><div><div class="xd-kicker">ORGANIZATIONAL READINESS</div><div class="xd-big"' . ($summary !== [] && strlen($big) > 110 ? ' style="font-size:21px;line-height:1.25"' : '') . '>' . ($summary !== [] ? esc_html($big) : $big) . '</div><div class="xd-desc">' . $desc . '</div></div>';
    $tiles = [
        [$arrow('Alignment'), 'Strategic Alignment', $capText('Alignment', 'Strong<br>Strengthening')],
        [$arrow('Execution'), 'Execution', $capText('Execution', 'Strengthening')],
        ['✓', 'Commitment Execution', $done['total'] ? $done['done'] . ' / ' . $done['total'] . ' completed' : ($demo ? 'Strong' : 'Still waiting for commitments')],
        ['◎', 'Organizational Learning', $demo ? 'Strong Emerging Capability' : '—'],
    ];
    $h .= '<div class="xd-metric-grid">';
    foreach ($tiles as [$icon, $label, $value]) {
        $color = ['↘' => '#d84a4a', '→' => '#b07c10'][$icon] ?? '';
        $style = $color !== '' ? ' style="color:' . $color . '"' : '';
        $h .= '<div class="xd-metric"><div class="xd-icon"' . $style . '>' . $icon . '</div><b>' . $label . '</b><small' . $style . '>' . $value . '</small></div>';
    }
    $h .= '</div></section>';

    // Quarter progression.
    $facts = static function (array $f): string {
        return '<ul><li>' . (int) $f['one_on_ones'] . ' structured alignment cycles</li><li>' . (int) $f['qbrs'] . ' quarterly business reviews</li><li>' . (int) $f['decisions'] . ' QBR decisions recorded</li><li>' . (int) $f['entries'] . ' activities submitted</li><li>' . (int) $f['people'] . ' people active</li></ul>';
    };
    $has = static fn (array $f): bool => array_sum($f) > 0;
    $h .= '<div class="xd-grid2"><section class="xd-card"><div class="xd-section-head"><h2 class="xd-section-title">' . esc_html('Q' . $prev['quarter'] . ' → Q' . $period['quarter']) . ' READINESS PROGRESSION</h2>' . xfd_link('xd-link', 'View Quarterly Evidence →', $qbrUrl) . '</div><div class="xd-qstory">';
    $h .= '<div class="xd-quarter xd-q3"><div class="xd-qtag">' . esc_html('Q' . $prev['quarter'] . ' ' . $prev['year']) . ' · BASELINE</div>'
        . (! $has($before) && $demo
            ? '<h3>Strategy Without Enough Evidence</h3><ul><li>ARP created and priorities aligned</li><li>Evidence coverage low</li><li>Execution largely unmeasured</li><li>Knowledge remained fragmented</li><li>Strategic baseline established</li></ul>'
            : '<h3>' . ($has($before) ? 'Recorded Evidence' : 'Still waiting for activity') . '</h3>' . $facts($before))
        . '</div><div class="xd-arrow">→</div>';
    $h .= '<div class="xd-quarter xd-q4"><div class="xd-qtag">' . esc_html('Q' . $period['quarter'] . ' ' . $period['year']) . ' · ACTIVE LEARNING</div>';
    if (! $has($now) && $demo) {
        $h .= '<h3>Strategy Generating Evidence &amp; Learning</h3><ul><li>4 structured alignment cycles</li><li>14 prior commitments completed</li><li>Member-need experiments and Scorecard refinement</li><li>Member Journey and activation process tested</li><li>Assumptions challenged; operating principles changed</li></ul>';
        $mini = [['14', 'Commitments Completed'], ['10', 'Activation Cases'], ['8/10', 'Clear Pathways']];
    } else {
        $h .= '<h3>' . ($has($now) ? 'Strategy Generating Evidence &amp; Learning' : 'Still waiting for activity') . '</h3>' . $facts($now);
        $mini = [[(string) $done['done'], 'Commitments Completed'], [(string) $now['one_on_ones'], 'Alignment Cycles'], [(string) $now['entries'], 'Activities']];
    }
    $h .= '<div class="xd-mini">';
    foreach ($mini as [$v, $l]) {
        $h .= '<div><strong>' . esc_html($v) . '</strong><span>' . esc_html($l) . '</span></div>';
    }
    $h .= '</div></div></div></section>';

    // Priorities.
    $h .= '<section class="xd-card"><div class="xd-section-head"><h2 class="xd-section-title">STRATEGIC PRIORITY INTELLIGENCE</h2>' . xfd_link('xd-link', 'View ARP →', $arpUrl) . '</div>';
    if ($arp['priorities'] !== []) {
        foreach (array_slice($arp['priorities'], 0, 5) as $i => $pr) {
            $sub = trim((string) $pr['description']) !== '' ? wp_trim_words(wp_strip_all_tags((string) $pr['description']), 16) : (int) $arp['arp']['year'] . ' Annual Readiness Plan';
            $h .= '<div class="xd-priority"><div class="xd-num">' . ($i + 1) . '</div><div><div class="xd-pname">' . esc_html((string) $pr['title']) . '</div><div class="xd-sub">' . esc_html($sub) . '</div></div><div><div class="xd-bar"><i style="width:' . xfd_progress((string) $pr['status']) . '%"></i></div></div><div class="xd-status">' . esc_html(xfd_status_label((string) $pr['status'])) . '</div></div>';
        }
    } elseif ($demo) {
        foreach ([['Establish SBOA Member Value Scorecard', 'Accountability · Get Real™ · Simplified after testing'], ['Design &amp; Launch Connected Member Journey', 'Alignment · Be Intentional™ · Need → response → outcome/learning'], ['Build Member-to-Solution Activation Process', 'Execution · Drive Growth™ · Tested across 10 cases']] as $i => [$t, $s]) {
            $h .= '<div class="xd-priority"><div class="xd-num">' . ($i + 1) . '</div><div><div class="xd-pname">' . $t . '</div><div class="xd-sub">' . $s . '</div></div><div><div class="xd-bar"><i style="width:100%"></i></div></div><div class="xd-status">Completed</div></div>';
        }
    } else {
        $h .= xfd_empty('Still waiting for strategic priorities from the Annual Readiness Plan.');
    }
    if (! $demo) {
        $h .= '<div style="margin-top:14px;padding:12px;background:#f3f8f1;border-radius:6px;font-size:11px;line-height:1.5"><b>INTELLIGENCE:</b> —</div>';
    } else {
        $h .= '<div style="margin-top:14px;padding:12px;background:#f3f8f1;border-radius:6px;font-size:11px;line-height:1.5"><b>INTELLIGENCE:</b> Completion did not simply validate the original plan. Execution generated evidence that changed how SBOA defines both member value and ecosystem activation.</div>';
    }
    $h .= '</section></div>';

    // COR + execution.
    $sampleCaps = [
        'Alignment' => ['↗ Strengthening', 'Strategic clarity and cross-functional alignment increased through Q4.'],
        'Accountability' => ['↗ Strengthening', 'Clearer ownership and stronger follow-through; value measurement became more focused.'],
        'Communication' => ['→ Stable', 'Operator and partner feedback increasingly entered the learning cycle.'],
        'Leadership' => ['↗ Strengthening', 'Leadership increasingly challenged assumptions rather than defending initial designs.'],
        'Execution' => ['↗ Strengthening', 'Execution increasingly aligned with strategic priorities and generated usable evidence.'],
    ];
    $h .= '<div class="xd-grid2 xd-equal"><section class="xd-card"><div class="xd-section-head"><h2 class="xd-section-title">COR CAPABILITY INTELLIGENCE</h2>' . xfd_link('xd-link', 'View Capability Evidence →', $qbrUrl) . '</div>';
    foreach ($caps as $c) {
        [$label, $copy] = $c['tone'] !== 'none'
            ? [$c['label'], 'Course scoring from ' . $c['people'] . ' ' . ($c['people'] === 1 ? 'person' : 'people') . ', compared with ' . $prev['label'] . '.']
            : ($demo ? $sampleCaps[$c['name']] : ['—', 'Still waiting for course scoring answers.']);
        $class = str_contains($label, '↗') ? 'xd-move' : (str_contains($label, '↘') ? 'xd-down' : 'xd-stable');
        $h .= '<div class="xd-caprow"><b>' . esc_html($c['name']) . '</b><span class="' . $class . '">' . esc_html($label) . '</span><span class="xd-capcopy">' . esc_html($copy) . '</span></div>';
    }
    $coverage = $now['entries'] > 0 ? number_format_i18n($now['entries']) . ' activities' : ($demo ? 'High / Active Learning' : 'Still waiting for activity');
    $h .= '</section><section class="xd-card"><div class="xd-section-head"><h2 class="xd-section-title">EXECUTION &amp; EVIDENCE</h2>' . xfd_link('xd-link', 'View Source Objects →', $qbrUrl) . '</div>'
        . '<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:15px">'
        . '<div class="xd-metric"><div class="xd-icon">✓</div><b>Commitment Completion</b><small>' . ($done['total'] ? $done['done'] . ' / ' . $done['total'] : ($demo ? '14 / 14' : 'Still waiting for commitments')) . '</small></div>'
        . '<div class="xd-metric"><div class="xd-icon">◎</div><b>Evidence Coverage</b><small>' . esc_html($coverage) . '</small></div>'
        . '<div class="xd-metric"><div class="xd-icon">↗</div><b>Decision Quality</b><small>' . ($demo ? 'Strengthening' : '—') . '</small></div></div>';
    if (! $demo) {
        $h .= '<div style="padding:13px;background:#f3f8f1;border-radius:6px;font-size:12px;line-height:1.5"><b>KEY INSIGHT</b><br>—</div>';
    } else {
        $h .= '<div style="padding:13px;background:#f3f8f1;border-radius:6px;font-size:12px;line-height:1.5"><b>KEY INSIGHT</b><br>Q4 shows a shift from measuring activity toward generating enough evidence to improve judgment. More data did not become the objective; better decisions did.</div>';
    }
    $h .= '</section></div>';

    // Learning flow (no recorded source yet).
    $h .= '<section class="xd-card xd-learning"><div class="xd-section-head"><h2 class="xd-section-title">ORGANIZATIONAL LEARNING — HOW UNDERSTANDING CHANGED</h2>' . xfd_link('xd-link', 'Explore Learning History →', $qbrUrl) . '</div>';
    $stages = [
            ['Strategic Hypothesis', 'More connected engagement should create greater member value.'],
            ['Evidence Generation', 'Scorecard + member needs + operator conversations + partner feedback.'],
            ['Assumption Challenged', 'Engagement volume does not reliably indicate member value.'],
            ['Revised Understanding', '<strong>Relevance &gt; Volume</strong>'],
            ['Operational Experiment', 'Connected Member Journey + Activation Process.'],
            ['New Evidence', '10 activation cases; 8 produced clear pathways.'],
            ['Second Learning', 'Partner referral ≠ ecosystem activation.'],
            ['Revised Operating Principle', '<strong>The right response to a need defines activation.</strong>'],
            ['New Leadership Question', 'What should be standardized, and where should judgment remain flexible?'],
        ];
    $h .= '<div class="xd-learnflow">';
    foreach ($stages as $i => [$t, $p]) {
        $h .= '<div class="xd-stage"><div class="xd-n">' . ($i + 1) . '</div><b>' . $t . '</b><p>' . ($demo ? $p : '—') . '</p></div>';
    }
    $h .= '</div></section>';

    // Risks and opportunities.
    $risks = array_merge(xfd_qbr_items($qbr, ['key_risks']), xfd_arp_items($arp, 'risk'));
    $opps = array_merge(xfd_qbr_items($qbr, ['organizational_opportunities']), xfd_arp_items($arp, 'opportunity'));
    $h .= '<div class="xd-intel-grid"><section class="xd-card"><div class="xd-section-head"><h2 class="xd-section-title">ORGANIZATIONAL RISKS &amp; WATCH AREAS</h2>' . xfd_link('xd-link', 'View All Risks →', $arpUrl) . '</div>';
    $h .= $risks !== [] ? xfd_signals($risks, '!', ' xd-risk') : ($demo ? xfd_sample_signals([
        ['Outcome Visibility', 'PERSISTENT', 'SBOA cannot consistently observe every downstream outcome. This remains an accepted limitation.'],
        ['Knowledge Concentration', 'IMPROVING', 'Important member knowledge can still remain inside individual relationships rather than organizational memory.'],
        ['Partner Reporting Consistency', 'STRUCTURAL', 'Partner outcome reporting remains variable and limits complete visibility.'],
        ['Standardization vs. Flexibility', 'EMERGING', 'Leadership must determine which learned practices should become standard and which require contextual judgment.'],
    ], '!', ' xd-risk') : xfd_empty('Still waiting for risks from the QBR synthesis or the Annual Readiness Plan.'));
    $h .= '</section><section class="xd-card"><div class="xd-section-head"><h2 class="xd-section-title">EMERGING STRATEGIC OPPORTUNITIES</h2>' . xfd_link('xd-link', 'Explore Opportunities →', $arpUrl) . '</div>';
    $h .= $opps !== [] ? xfd_signals($opps, '↗', '') : ($demo ? xfd_sample_signals([
        ['Predictive Member Relevance', '', 'Recurring need patterns could eventually help SBOA anticipate member needs.'],
        ['Needs-Driven Education Strategy', '', 'Member-need patterns can inform future educational programming and resource allocation.'],
        ['Evidence-Driven Partner Strategy', '', 'Evidence can reveal which partner capabilities address recurring needs and where ecosystem gaps exist.'],
        ['Organizational Memory', '', 'Relationship knowledge can become shared organizational understanding rather than remain individually held.'],
    ], '↗', '') : xfd_empty('Still waiting for opportunities from the QBR synthesis or the Annual Readiness Plan.'));
    $h .= '</section></div>';

    // Assumptions.
    $assumptions = xfd_arp_items($arp, 'assumption');
    $h .= '<section class="xd-card" style="margin-bottom:18px"><div class="xd-section-head"><h2 class="xd-section-title">ASSUMPTIONS &amp; INTELLIGENCE CHANGES</h2>' . xfd_link('xd-link', 'View Evidence →', $arpUrl) . '</div>';
    if ($assumptions !== []) {
        $h .= '<div class="xd-assumptions">';
        foreach (array_slice($assumptions, 0, 4) as $a) {
            $h .= '<div class="xd-assump"><small>Assumption</small><b>' . esc_html($a['text']) . '</b><p>' . xfd_source_tag($a['label'], $a['url']) . '</p></div>';
        }
        $h .= '</div>';
    } elseif ($demo) {
        $h .= '<div class="xd-assumptions">';
        foreach ([['Challenged', 'More engagement creates more member value.', 'Q4 evidence shifted the thesis from engagement volume toward relevance of interaction.'], ['Transformed', 'Activation means partner referral.', 'Activation broadened to the most relevant response: education, information, expertise, resource, relationship, or provider.'], ['Reinforced', 'Small amounts of consistent evidence can improve decisions.', 'Scorecard simplification and repeated experiments reinforced minimum useful structure.'], ['Unresolved', 'Which practices should become standard?', 'The next leadership challenge is preserving contextual judgment while institutionalizing what works.']] as [$s, $t, $p]) {
            $h .= '<div class="xd-assump"><small>' . $s . '</small><b>' . $t . '</b><p>' . $p . '</p></div>';
        }
        $h .= '</div>';
    } else {
        $h .= xfd_empty('Still waiting for assumptions from the Annual Readiness Plan.');
    }
    $h .= '</section>';

    // Decisions.
    $decisions = xfd_qbr_decisions($company, $period);
    $h .= '<section class="xd-decisions"><div class="xd-section-head"><h2 class="xd-section-title">DECISIONS REQUIRING EXECUTIVE ATTENTION</h2>' . xfd_link('xd-link', 'View All Decisions →', $qbrUrl) . '</div>';
    if ($decisions !== []) {
        $h .= '<div class="xd-decision-grid">';
        foreach (array_slice($decisions, 0, 4) as $i => $d) {
            $h .= '<div class="xd-decision"><b>' . esc_html((string) $d['decision']) . '</b><p>' . esc_html((string) $d['next_step']) . '</p>' . xfd_link('xd-act' . ($i === 0 ? ' xd-primary' : ''), 'Explore Evidence', xfd_source_url('fusion_qbr_wizard', ['qbr_id' => (int) $d['qbr_id']])) . '</div>';
        }
        $h .= '</div>';
    } elseif ($demo) {
        $h .= '<div class="xd-decision-grid">';
        foreach ([['Make Relevance the Standard for Member Engagement', 'Evaluate interactions based on whether they address a meaningful member need.', 'Explore Evidence', $qbrUrl], ['Define What Becomes Standard Practice', 'Retain minimum useful structure without recreating the over-engineering risk Q4 helped reduce.', 'Explore Pattern', $qbrUrl], ['Measure Ecosystem Activation by Value', 'Use the most relevant response to a meaningful need—not partner referral alone—as the operating definition.', 'Review Learning', $qbrUrl], ['Carry Q4 Learning Into the Next ARP', 'Bring validated, challenged and changed assumptions, risks, opportunities and unresolved questions into planning.', 'Open ARP Context', $arpUrl]] as $i => [$t, $p, $b, $u]) {
            $h .= '<div class="xd-decision"><b>' . $t . '</b><p>' . $p . '</p>' . xfd_link('xd-act' . ($i === 0 ? ' xd-primary' : ''), $b, $u) . '</div>';
        }
        $h .= '</div>';
    } else {
        $h .= xfd_empty('Still waiting for decisions from the ' . $period['label'] . ' Quarterly Business Review.');
    }

    return $h . '</section></div></main></div>';
}

function xfd_leadership_shortcode(): string
{
    xfd_no_cache();
    $ctx = xfd_context('/leadership-dashboard/');
    if (isset($ctx['error'])) {
        return xfd_message($ctx['error']);
    }

    $company = $ctx['company'];
    $period = $ctx['period'];
    $demo = xfd_is_demo($company);

    $all = xfd_conversations($company);
    $leaders = array_values(array_unique(array_map(static fn ($c) => (int) $c['leader_user_id'], $all)));

    $leader = isset($_GET['xfd_leader']) ? absint($_GET['xfd_leader']) : 0;
    if (! empty($ctx['executive'])) {
        if (! in_array($leader, $leaders, true)) {
            $leader = in_array($ctx['user'], $leaders, true) ? $ctx['user'] : ($leaders[0] ?? 0);
        }
    } else {
        $leader = in_array($ctx['user'], $leaders, true) ? $ctx['user'] : 0;
    }

    // Pair syntheses stay with that leader, or with company owner, executive and Super Admin.
    $showPairs = ! empty($ctx['executive']) || $leader === $ctx['user'];

    $arp = xfd_arp($company, $period['year']);
    $mine = $leader > 0 ? array_values(array_filter($all, static fn ($c) => (int) $c['leader_user_id'] === $leader)) : [];
    $commitments = $leader > 0 ? xfd_one_on_one_commitments($company, $period['end'], $leader) : [];
    $done = xfd_completion($commitments);
    $caps = xfd_capabilities($company, $period);
    $byCap = array_column($caps, null, 'name');
    $activity = xfd_activity($company, $period);
    $qbr = xfd_qbr_syntheses($company, $period);
    $pairs = $showPairs && $leader > 0 ? xfd_one_on_one_syntheses($company, $leader, $period) : [];
    $qbrUrl = $qbr !== [] ? $qbr[0]['url'] : xfd_source_url('fusion_qbr_wizard', []);
    $ooUrl = xfd_source_url('fusion_one_on_one_wizard', []);
    $name = $leader > 0 ? xfd_person_name($leader) : 'No leader yet';

    $people = [];
    foreach ($mine as $c) {
        $id = (int) $c['employee_user_id'];
        $people[$id] ??= 0;
        if ($c['status'] === 'completed' && $c['at'] !== null && $c['at'] >= $period['start'] && $c['at'] < $period['end']) {
            $people[$id]++;
        }
    }

    $attention = [];
    $today = gmdate('Y-m-d');
    foreach ($commitments as $k) {
        if ($showPairs && $k['status'] !== 'done' && ! empty($k['due_date']) && substr((string) $k['due_date'], 0, 10) < $today) {
            $attention[] = ['Overdue Commitment', (string) $k['title'], 'Due ' . xfd_date((string) $k['due_date']) . '.', 'Review Commitment →', xfd_source_url('fusion_one_on_one_wizard', ['conversation_id' => (int) $k['conversation_id']])];
        }
    }
    foreach ($arp['priorities'] as $pr) {
        if ($pr['status'] === 'at_risk') {
            $attention[] = ['Priority at Risk', (string) $pr['title'], 'Marked at risk in the Annual Readiness Plan.', 'View ARP →', xfd_source_url('fusion_arp_wizard', ['arp_id' => (int) $arp['arp']['id']])];
        }
    }
    foreach ($people as $id => $count) {
        if ($count === 0) {
            $attention[] = ['Watch Signal', xfd_person_name($id), 'No completed 1-on-1 in ' . $period['label'] . '.', 'Open 1-on-1 →', $ooUrl];
        }
    }

    $signal = static function (string $cap, string $sample) use ($byCap, $demo): string {
        if ($byCap[$cap]['tone'] !== 'none') {
            return $byCap[$cap]['label'];
        }

        return $demo ? $sample : 'Still waiting for course scoring';
    };

    $h = xfd_styles('leadership') . '<div class="xfd-lead">';
    $h .= '<div class="xd-ribbon"><div><h1>Leadership Dashboard</h1><p>Organizational Readiness Intelligence • ' . esc_html($ctx['company_name']) . '</p></div>'
        . '<div class="xd-actions">' . xfd_link('xd-btn xd-outline', 'View Source Objects', $qbrUrl)
        . '<a class="xd-btn xd-green" href="" onclick="location.reload();return false;">Refresh Intelligence</a></div></div>';

    $h .= '<div class="xd-context"><div class="xd-crumb"><strong>' . esc_html($ctx['company_name']) . '</strong> &nbsp;›&nbsp; Leadership Intelligence</div><form class="xd-period" method="get">' . xfd_selects($ctx, 'xd-ctl');
    if ($ctx['executive'] && count($leaders) > 1) {
        $h .= '<select class="xd-ctl" name="xfd_leader" onchange="' . xfd_go() . '">';
        foreach ($leaders as $id) {
            $h .= '<option value="' . $id . '"' . selected($id, $leader, false) . '>' . esc_html(xfd_person_name($id)) . '</option>';
        }
        $h .= '</select>';
    } else {
        $h .= '<span>• ' . esc_html($name) . '</span>';
    }
    $h .= '</form></div><main>';

    // Hero.
    $summary = xfd_qbr_items($qbr, ['executive_summary']);
    if ($summary !== []) {
        [$head, $rest] = xfd_split_summary($summary[0]['text']);
        $title = '<h2' . (strlen($head) > 110 ? ' style="font-size:21px;line-height:1.25"' : '') . '>' . esc_html($head) . '</h2><p>' . ($rest !== '' ? esc_html($rest) . '<br><br>' : '') . xfd_source_tag($summary[0]['label'], $summary[0]['url']) . '</p>';
    } elseif ($demo) {
        $title = '<h2>Readiness is strengthening as execution catches up with strategic alignment.</h2><p>Q4 evidence shows stronger alignment, improving execution discipline and consistent commitment completion. The primary leadership question has shifted from creating structure to deciding what should become standard practice—and where judgment should remain flexible.</p>';
    } else {
        $title = '<h2>—</h2><p>Still waiting for the AI synthesis from the ' . esc_html($period['label']) . ' Quarterly Business Review.</p>';
    }
    $signals = [
        ['Alignment', $signal('Alignment', '↑ Strengthening')],
        ['Execution', $signal('Execution', '↑ Strengthening')],
        ['Commitment Completion', $done['total'] ? $done['done'] . ' / ' . $done['total'] . ' completed' : ($demo ? 'Strong' : 'Still waiting for commitments')],
        ['Evidence Coverage', $activity['entries'] > 0 ? $activity['entries'] . ' activities' : ($demo ? 'High / Active Learning' : 'Still waiting for activity')],
    ];
    $h .= '<section class="xd-hero"><div><div class="xd-eyebrow">Current Group Understanding</div>' . $title . '</div><div class="xd-signals">';
    foreach ($signals as [$l, $v]) {
        $state = str_contains($v, '↘') ? ' xd-down' : (str_contains($v, '→') ? ' xd-watch' : '');
        $h .= '<div class="xd-signal"><b>' . esc_html($l) . '</b><span class="xd-state' . $state . '">' . esc_html($v) . '</span></div>';
    }
    $h .= '</div></section><div class="xd-grid"><div class="xd-stack">';

    // Attention.
    if ($attention === [] && $demo) {
        $attention = [
            ['Persistent Pattern', 'Outcome Visibility', 'Recurring across outcome tracing, follow-through work, partner feedback and activation testing. This is an accepted limitation—not an execution failure.', 'Explore Pattern →', $qbrUrl],
            ['Emerging Tension', 'Standardization vs. Flexibility', 'Q4 created useful structure. Leadership now needs to determine what should become standard and where contextual judgment should remain intentional.', 'View Evidence →', $qbrUrl],
            ['Watch Signal', 'Workload Sustainability', "Scott's monthly signal moved 3 → 3 → 4 → 3. Variable, but not currently an alarm condition.", 'View Trend →', $ooUrl],
        ];
    }
    $h .= '<section class="xd-card"><h3>What Requires Your Attention</h3><div class="xd-sub">Signals prioritized from current evidence.</div>';
    if ($attention === []) {
        $h .= xfd_empty('Nothing is overdue, at risk or missing a 1-on-1 this quarter.');
    } else {
        $h .= '<div class="xd-attention">';
        foreach (array_slice($attention, 0, 3) as [$tag, $t, $p, $l, $u]) {
            $h .= '<div class="xd-att"><div class="xd-tag">' . esc_html($tag) . '</div><h4 title="' . esc_attr($t) . '">' . esc_html($t) . '</h4><p>' . esc_html($p) . '</p><div class="xd-link"><a style="color:inherit;text-decoration:none"' . ($u !== '' ? ' href="' . esc_url($u) . '"' : '') . '>' . esc_html($l) . '</a></div></div>';
        }
        $h .= '</div>';
    }
    $h .= '</section>';

    // Trends: the real series come from private 1-on-1 preparation answers and are not read.
    $h .= '<section class="xd-card"><h3>Alignment &amp; Execution Movement</h3>';
    if ($demo) {
        $h .= '<div class="xd-sub">Four consecutive leadership alignment cycles • September–December 2026</div><div class="xd-trend">'
            . '<div class="xd-trendbox"><h4>Strategic Alignment</h4><div class="xd-sub">Employee clarity 4 → 4 → 5 → 5 &nbsp;•&nbsp; Leader assessment 3 → 4 → 4 → 5</div><div class="xd-mini"><div class="xd-line"><svg viewBox="0 0 300 90"><polyline points="0,32 95,32 190,10 285,10" fill="none" stroke="#78ae42" stroke-width="4"/><polyline points="0,65 95,32 190,32 285,10" fill="none" stroke="#1e3562" stroke-width="4"/><g fill="#78ae42"><circle cx="0" cy="32" r="5"/><circle cx="95" cy="32" r="5"/><circle cx="190" cy="10" r="5"/><circle cx="285" cy="10" r="5"/></g><g fill="#1e3562"><circle cx="0" cy="65" r="5"/><circle cx="95" cy="32" r="5"/><circle cx="190" cy="32" r="5"/><circle cx="285" cy="10" r="5"/></g></svg></div></div><div class="xd-months"><span>SEP</span><span>OCT</span><span>NOV</span><span>DEC</span></div></div>'
            . '<div class="xd-trendbox"><h4>Observed Progress</h4><div class="xd-sub">Jim\'s assessment 2 → 3 → 4 → 4</div><div class="xd-mini"><div class="xd-line"><svg viewBox="0 0 300 90"><polyline points="0,75 95,52 190,27 285,27" fill="none" stroke="#78ae42" stroke-width="4"/><g fill="#78ae42"><circle cx="0" cy="75" r="5"/><circle cx="95" cy="52" r="5"/><circle cx="190" cy="27" r="5"/><circle cx="285" cy="27" r="5"/></g></svg></div></div><div class="xd-months"><span>SEP</span><span>OCT</span><span>NOV</span><span>DEC</span></div></div>'
            . '</div><div class="xd-insight"><strong>Memory Layer Interpretation:</strong> Strategic clarity existed before execution evidence. Across Q4, execution increasingly caught up with alignment.</div>';
    } else {
        $h .= xfd_empty('— Not available yet.');
    }
    $h .= '</section>';

    // Priorities.
    $h .= '<section class="xd-card"><h3>Strategic Priorities &amp; Execution</h3><div class="xd-sub">ARP priorities interpreted through ' . esc_html($period['label']) . ' execution evidence.</div>';
    if ($arp['priorities'] !== []) {
        $rows = array_map(static fn ($pr) => [(string) $pr['title'], xfd_status_label((string) $pr['status']), wp_trim_words(wp_strip_all_tags((string) $pr['description']), 32)], array_slice($arp['priorities'], 0, 5));
    } elseif ($demo) {
        $rows = [
            ['Establish the SBOA Member Value Scorecard', 'Built + Refined', 'Initial measures were tested and activity-oriented measures removed as leadership learned to distinguish activity from member value.'],
            ['Design and Launch the Connected Member Journey', 'Established', 'Need → Relevant Response → Ownership → Handoff → Follow-through → Outcome → Learning.'],
            ['Build the Member-to-Solution Activation Process', 'Tested', '10 cases tested; 8 followed a clear pathway. Evidence changed the definition of successful activation beyond partner referral.'],
        ];
    } else {
        $rows = [];
        $h .= xfd_empty('Still waiting for strategic priorities from the Annual Readiness Plan.');
    }
    foreach ($rows as $i => [$t, $pill, $p]) {
        $h .= '<div class="xd-priority"><div class="xd-priority-head"><div class="xd-num">' . ($i + 1) . '</div><h4>' . esc_html($t) . '</h4><span class="xd-pill">' . esc_html($pill) . '</span></div>' . ($p !== '' ? '<p>' . esc_html($p) . '</p>' : '') . '</div>';
    }
    if ($done['total']) {
        $h .= '<div class="xd-insight"><strong>Commitment Evidence:</strong> ' . (int) $done['done'] . ' of ' . (int) $done['total'] . ' commitments from these 1-on-1s are completed, through ' . esc_html($period['label']) . '.</div>';
    } elseif ($demo) {
        $h .= '<div class="xd-insight"><strong>Commitment Evidence:</strong> All 14 prior Scott/Jim commitments were completed by year-end. Completion is not treated as proof that every original hypothesis was correct; several completed commitments generated learning that changed the operating model.</div>';
    }
    $h .= '</section>';

    // COR bars.
    $sample = ['Alignment' => [88, 'Strengthening ↑'], 'Accountability' => [82, 'Strengthening ↑'], 'Communication' => [68, 'Developing →'], 'Leadership' => [78, 'Strengthening ↑'], 'Execution' => [84, 'Strengthening ↑']];
    $h .= '<section class="xd-card"><h3>COR Capability Intelligence</h3><div class="xd-sub">Current interpretation of organizational readiness conditions. No invented composite scores.</div>';
    foreach ($caps as $c) {
        [$width, $label] = $c['tone'] !== 'none'
            ? [(int) round($c['average'] / 5 * 100), $c['label']]
            : ($demo ? $sample[$c['name']] : [0, '—']);
        $h .= '<div class="xd-cap"><b>' . esc_html($c['name']) . '</b><div class="xd-bar"><div class="xd-fill" style="width:' . $width . '%"></div></div><div class="xd-move' . (str_contains($label, '↘') ? ' xd-move-down' : (str_contains($label, '→') ? ' xd-move-flat' : '')) . '">' . esc_html($label) . '</div></div>';
    }
    $h .= '</section>';

    // Development.
    $dev = xfd_qbr_items($pairs, ['development_summary']);
    $h .= '<section class="xd-card"><h3>Development Intelligence</h3>';
    if ($dev !== []) {
        $h .= '<div class="xd-sub">From ' . xfd_source_tag($dev[0]['label'], $dev[0]['url']) . '</div><div class="xd-insight"><strong>Development Pattern:</strong> ' . esc_html($dev[0]['text']) . '</div>';
    } elseif ($demo && $showPairs) {
        $h .= '<div class="xd-sub">Authorized developmental pattern • Scott Gusso</div><h4 style="color:var(--navy);font-size:18px;margin:0">Judgment at Scale</h4><div class="xd-devflow"><span class="xd-step">Build Structure</span><span class="xd-arrow">→</span><span class="xd-step">Test</span><span class="xd-arrow">→</span><span class="xd-step">Simplify</span><span class="xd-arrow">→</span><span class="xd-step">Act with Incomplete Evidence</span><span class="xd-arrow">→</span><span class="xd-step">Exercise Judgment</span></div><div class="xd-insight"><strong>Development Pattern:</strong> Evidence across four alignment cycles indicates increasing ability to distinguish meaningful signals from merely available data and preserve flexibility where context matters.</div>';
    } else {
        $h .= xfd_empty($showPairs ? 'Still waiting for the AI synthesis from a ' . $period['label'] . ' 1-on-1.' : 'Visible to this leader only.');
    }
    $h .= '</section>';

    // Recent learning.
    $learn = xfd_qbr_items($qbr, ['organizational_strengths']);
    $h .= '<section class="xd-card xd-learning"><h3>Recent Organizational Learning</h3>';
    if ($learn !== []) {
        $h .= '<div class="xd-eyebrow">From the quarterly business review</div><div class="xd-quote">' . esc_html($learn[0]['text']) . '</div><div class="xd-evidence">';
        foreach (array_slice($learn, 1, 5) as $l) {
            $h .= '<span class="xd-chip">' . esc_html($l['text']) . '</span>';
        }
        $h .= '</div><div class="xd-link">' . xfd_source_tag('View Supporting Evidence', $learn[0]['url']) . '</div>';
    } elseif ($demo) {
        $h .= '<div class="xd-eyebrow">High-confidence converging pattern</div><div class="xd-quote">Relevant engagement is becoming a more useful definition of member value than engagement volume.</div><p class="xd-sub">Evidence converged across multiple objects and experiments rather than from a single observation.</p><div class="xd-evidence"><span class="xd-chip">Member-Need Pilot</span><span class="xd-chip">Scorecard Refinement</span><span class="xd-chip">Operator Conversations</span><span class="xd-chip">Connected Member Journey</span><span class="xd-chip">Activation Testing</span></div><div class="xd-link"><a style="color:inherit;text-decoration:none"' . ($qbrUrl !== '' ? ' href="' . esc_url($qbrUrl) . '"' : '') . '>View Supporting Evidence →</a></div>';
    } else {
        $h .= xfd_empty('Still waiting for the AI synthesis from the ' . $period['label'] . ' Quarterly Business Review.');
    }
    $h .= '</section></div>';

    // Sidebar.
    $row = static fn (string $b, string $s): string => '<div class="xd-decision"><b>' . esc_html($b) . '</b><span>' . esc_html($s) . '</span></div>';
    $h .= '<aside class="xd-stack"><section class="xd-sidebox"><h3>Leadership Context</h3>'
        . $row('Organization', $ctx['company_name']) . $row('Leader', $name) . $row('Review Period', $period['label']) . $row('Intelligence Mode', 'On-Demand / Refresh Requested')
        . '</section><section class="xd-sidebox"><h3>Recommended Leadership Attention</h3>';
    $recs = xfd_qbr_items($pairs, ['recommended_follow_up', 'suggested_coaching_topics']);
    if ($recs !== []) {
        foreach (array_slice($recs, 0, 3) as $i => $r) {
            $h .= '<div class="xd-decision"><b>' . ($i + 1) . '. ' . esc_html($r['text']) . '</b><span>' . xfd_source_tag($r['label'], $r['url']) . '</span></div>';
        }
    } elseif ($demo) {
        $h .= $row('1. Define What Becomes Standard', 'Determine which elements of the Scorecard, Member Journey and Activation Process should be standardized, kept flexible, modified or stopped.')
            . $row('2. Preserve Judgment', 'Avoid recreating the over-engineering risk that Q4 evidence helped reduce.')
            . $row('3. Carry Learning Forward', 'Ensure Q4 assumptions challenged, revised principles and unresolved questions enter the next ARP.');
    } else {
        $h .= xfd_empty($showPairs ? 'Still waiting for the AI synthesis from a ' . $period['label'] . ' 1-on-1.' : 'Visible to this leader only.');
    }
    $h .= '<a class="xd-btn xd-green" style="width:100%;margin-top:8px"' . ($ooUrl !== '' ? ' href="' . esc_url($ooUrl) . '"' : '') . '>Review Commitments</a></section>'
        . '<section class="xd-sidebox"><h3>Evidence Provenance</h3><div class="xd-sub">Current intelligence is derived from authorized evidence across ARP, QBR, 1-on-1 cycles, commitments and course activity. Private preparation and raw reflections are not displayed.</div>'
        . '<a class="xd-btn xd-outline" style="width:100%"' . ($qbrUrl !== '' ? ' href="' . esc_url($qbrUrl) . '"' : '') . '>View Source Objects</a></section>';

    return $h . '</aside></div></main></div>';
}

add_shortcode('fusion_executive_dashboard', 'xfd_executive_shortcode');
add_shortcode('fusion_leadership_dashboard', 'xfd_leadership_shortcode');
