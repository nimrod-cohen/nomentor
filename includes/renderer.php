<?php
/**
 * Nomentor Static HTML Renderer
 *
 * Converts the JSON layout stored in _nomentor_layout post meta
 * into clean, lightweight static HTML.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/lucide-icons.php';
require_once __DIR__ . '/image-optimizer.php';

/**
 * Resolve a color value: $name → var(--nm-name), hex → hex
 */
function nomentor_resolve_color($value) {
  if (!$value || !is_string($value) || $value[0] !== '$') return $value;
  $name = substr($value, 1);
  return 'var(--nm-' . preg_replace('/\s+/', '-', $name) . ')';
}

function nomentor_generate_static_html($post) {
  $title = esc_html($post->post_title);
  $layout_json = get_post_meta($post->ID, '_nomentor_layout', true);
  $rows = $layout_json ? json_decode($layout_json, true) : [];

  if (!is_array($rows)) $rows = [];

  // Load typography settings (page overrides global)
  $global_raw = get_option('nomentor_global_settings', '{}');
  $global = json_decode($global_raw, true) ?: [];
  $page_raw = get_post_meta($post->ID, '_nomentor_page_settings', true);
  $page = $page_raw ? json_decode($page_raw, true) : [];

  $desktop = nomentor_merge_settings($global, $page, 'desktop');
  $tablet = nomentor_merge_settings($global, $page, 'tablet');
  $mobile = nomentor_merge_settings($global, $page, 'mobile');

  // Build CSS color variables from palette (page colors override global by name)
  $global_colors = $global['colors'] ?? [];
  $page_colors = $page['colors'] ?? [];
  $merged_colors = $global_colors;
  foreach ($page_colors as $pc) {
    $found = false;
    foreach ($merged_colors as $i => $gc) {
      if ($gc['name'] === $pc['name']) { $merged_colors[$i] = $pc; $found = true; break; }
    }
    if (!$found) $merged_colors[] = $pc;
  }
  $color_vars_css = '';
  foreach ($merged_colors as $c) {
    $var_name = preg_replace('/\s+/', '-', $c['name']);
    $color_vars_css .= '      --nm-' . esc_attr($var_name) . ': ' . esc_attr($c['value']) . ";\n";
  }

  $raw_font = $desktop['fontFamily'] ?: '';
  $font_family = esc_attr($raw_font ?: "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif");

  // Collect all Google Font families used (desktop, tablet, mobile)
  $google_fonts = [];
  foreach ([$desktop, $tablet, $mobile] as $vp) {
    $f = $vp['fontFamily'] ?? '';
    if ($f && !str_contains($f, ',')) $google_fonts[$f] = true;
  }
  $font_embed = '';
  if (!empty($google_fonts)) {
    $families = array_map(function($f) { return urlencode($f) . ':wght@300;400;500;600;700'; }, array_keys($google_fonts));
    $font_embed = '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n"
      . '  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n"
      . '  <link href="https://fonts.googleapis.com/css2?family=' . implode('&family=', $families) . '&display=swap" rel="stylesheet">';
  }

  // Tablet/mobile font families (for media queries)
  $tablet_font = $tablet['fontFamily'] ? 'font-family: ' . esc_attr($tablet['fontFamily']) . '; ' : '';
  $mobile_font = $mobile['fontFamily'] ? 'font-family: ' . esc_attr($mobile['fontFamily']) . '; ' : '';

  // Make effective sizes available to nomentor_build_style
  $default_sizes = ['xs' => 0.75, 'sm' => 0.875, 'base' => 1, 'lg' => 1.125, 'xl' => 1.25, '2xl' => 1.5, '3xl' => 1.875, '4xl' => 2.25];
  global $_nomentor_effective_sizes, $_nomentor_effective_heading_sizes;
  $_nomentor_effective_sizes = array_merge($default_sizes, $desktop['sizes'] ?? []);
  $default_heading_sizes = ['h1' => 2.5, 'h2' => 2, 'h3' => 1.75, 'h4' => 1.5, 'h5' => 1.25, 'h6' => 1];
  $_nomentor_effective_heading_sizes = array_merge($default_heading_sizes, $desktop['headingSizes'] ?? []);

  // Init visibility collector
  global $_nomentor_hidden_elements;
  $_nomentor_hidden_elements = [];

  // Init responsive props collector
  global $_nomentor_responsive_props;
  $_nomentor_responsive_props = [];

  // Init per-element CSS collector
  global $_nomentor_element_css;
  $_nomentor_element_css = [];

  // Reset effects tracking
  global $_nomentor_has_entrance;
  $_nomentor_has_entrance = false;
  global $_nomentor_has_play_in_view;
  $_nomentor_has_play_in_view = false;

  // Set current slug for image optimizer
  global $_nomentor_current_slug;
  $_nomentor_current_slug = $post->post_name;

  // Pinned rows (sticky video etc.): classes per row + the CSS that drives them
  global $_nomentor_video_pause_form;
  $_nomentor_video_pause_form = false;
  $pin_css = nomentor_pin_layout($rows);
  global $_nomentor_has_drawer, $_nomentor_has_accordion;
  $_nomentor_has_drawer = false;
  $_nomentor_has_accordion = false;

  $body = '';
  foreach ($rows as $row) {
    $body .= nomentor_render_row($row);
  }

  if (empty($body)) {
    $body = '<p>' . $title . '</p>';
  }

  // Build responsive image CSS
  global $_nomentor_responsive_images;
  $responsive_css = '';
  if (!empty($_nomentor_responsive_images)) {
    $tablet_rules = '';
    $mobile_rules = '';
    foreach ($_nomentor_responsive_images as $id => $vps) {
      $cls = '.nm-img-' . esc_attr($id);
      if (!empty($vps['tablet'])) {
        $parts = [];
        if (!empty($vps['tablet']['width'])) $parts[] = 'width: ' . esc_attr($vps['tablet']['width']);
        if (!empty($vps['tablet']['height'])) $parts[] = 'height: ' . esc_attr($vps['tablet']['height']);
        if ($parts) $tablet_rules .= '      ' . $cls . ' { ' . implode('; ', $parts) . " }\n";
      }
      if (!empty($vps['mobile'])) {
        $parts = [];
        if (!empty($vps['mobile']['width'])) $parts[] = 'width: ' . esc_attr($vps['mobile']['width']);
        if (!empty($vps['mobile']['height'])) $parts[] = 'height: ' . esc_attr($vps['mobile']['height']);
        if ($parts) $mobile_rules .= '      ' . $cls . ' { ' . implode('; ', $parts) . " }\n";
      }
    }
    if ($tablet_rules) $responsive_css .= "    @media (max-width: 1024px) {\n{$tablet_rules}    }\n";
    if ($mobile_rules) $responsive_css .= "    @media (max-width: 768px) {\n{$mobile_rules}    }\n";
  }
  $_nomentor_responsive_images = [];

  // Build responsive props CSS (spacing, border, display overrides per viewport)
  // Desktop values go in plain CSS (no media query) since they were removed from inline styles.
  // Tablet/mobile go in media queries. All compete at the same specificity.
  global $_nomentor_responsive_props;
  if (!empty($_nomentor_responsive_props)) {
    $desktop_props = '';
    $tablet_props = '';
    $mobile_props = '';
    foreach ($_nomentor_responsive_props as $id => $vps) {
      $sel = '#' . esc_attr($id) . ', .nm-el-' . esc_attr($id);
      if (!empty($vps['desktop'])) {
        $desktop_props .= "    {$sel} { " . implode('; ', $vps['desktop']) . " }\n";
      }
      if (!empty($vps['tablet'])) {
        $tablet_props .= "      {$sel} { " . implode('; ', $vps['tablet']) . " }\n";
      }
      if (!empty($vps['mobile'])) {
        $mobile_props .= "      {$sel} { " . implode('; ', $vps['mobile']) . " }\n";
      }
    }
    if ($desktop_props) $responsive_css .= $desktop_props;
    if ($tablet_props) $responsive_css .= "    @media (max-width: 1024px) {\n{$tablet_props}    }\n";
    if ($mobile_props) $responsive_css .= "    @media (max-width: 768px) {\n{$mobile_props}    }\n";
  }
  $_nomentor_responsive_props = [];

  // Build visibility CSS (hide elements per viewport)
  // Emitted AFTER responsive props so display:none overrides display:flex by source order.
  global $_nomentor_hidden_elements;
  if (!empty($_nomentor_hidden_elements)) {
    $desktop_hide = $tablet_hide = $mobile_hide = '';
    foreach ($_nomentor_hidden_elements as $id => $vps) {
      $cls = '.nm-el-' . esc_attr($id);
      if (!empty($vps['desktop'])) $desktop_hide .= "    {$cls} { display: none; }\n";
      if (!empty($vps['tablet'])) $tablet_hide .= "      {$cls} { display: none; }\n";
      if (!empty($vps['mobile'])) $mobile_hide .= "      {$cls} { display: none; }\n";
    }
    if ($desktop_hide) $responsive_css .= "    @media (min-width: 1025px) {\n{$desktop_hide}    }\n";
    if ($tablet_hide) $responsive_css .= "    @media (min-width: 769px) and (max-width: 1024px) {\n{$tablet_hide}    }\n";
    if ($mobile_hide) $responsive_css .= "    @media (max-width: 768px) {\n{$mobile_hide}    }\n";
  }
  $_nomentor_hidden_elements = [];

  // Emit per-element CSS rules
  global $_nomentor_element_css;
  if (!empty($_nomentor_element_css)) {
    $responsive_css .= implode("\n", $_nomentor_element_css) . "\n";
  }
  $_nomentor_element_css = [];

  // Scripts: global first, then page-level
  $head_scripts = '';
  $page_scripts = '';
  $all_scripts = array_merge(
    (is_array($global['scripts'] ?? null)) ? $global['scripts'] : [],
    (is_array($page['scripts'] ?? null)) ? $page['scripts'] : []
  );
  foreach ($all_scripts as $s) {
    $src = trim($s['url'] ?? '');
    if (!$src) continue;
    $tag = '<script src="' . esc_url($src) . '"></script>' . "\n";
    if (($s['position'] ?? 'body') === 'head') $head_scripts .= '  ' . $tag;
    else $page_scripts .= $tag;
  }
  // Effects: CSS goes inline in <style>, entrance observer at end of body
  $effects_css = nomentor_effects_css();
  $page_scripts .= nomentor_effects_entrance_script();
  $page_scripts .= nomentor_play_in_view_script();
  $page_scripts .= nomentor_video_pause_form_script();
  $page_scripts .= nomentor_drawer_script();
  // Emitted after the pin rules on purpose: a drawer that follows a covering
  // row must stay fixed, not inherit that row's position:relative.
  $late_css = nomentor_drawer_css() . nomentor_accordion_css();

  // Page direction
  $direction = 'rtl';
  if (!empty($page['direction'])) $direction = esc_attr($page['direction']);
  elseif (!empty($global['direction'])) $direction = esc_attr($global['direction']);

  // Meta tags
  $meta_tags = '';
  if (!empty($page['meta']) && is_array($page['meta'])) {
    foreach ($page['meta'] as $m) {
      $name = trim($m['name'] ?? '');
      $content = esc_attr($m['content'] ?? '');
      if (!$name) continue;
      // Use property attr for og: and twitter: prefixes, name attr otherwise
      $attr = (str_starts_with($name, 'og:') || str_starts_with($name, 'twitter:')) ? 'property' : 'name';
      $meta_tags .= '  <meta ' . $attr . '="' . esc_attr($name) . '" content="' . $content . '">' . "\n";
    }
  }

  return <<<HTML
<!DOCTYPE html>
<html lang="he" dir="{$direction}">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$title}</title>
{$meta_tags}
  {$font_embed}
  <style>
    :root {
{$color_vars_css}    }
    html { scroll-behavior: smooth; }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: {$font_family}; line-height: 1.6; font-size: {$desktop['base']}px; }
    .nm-grid { display: grid; gap: 1rem; width: 100%; min-width: 0; }
    .nm-cell { display:flex; flex-direction:column; min-height:1rem; min-width: 0; }
    img { max-width: 100%; height: auto; }
    .nm-btn { display:inline-flex; align-items:center; justify-content:center; gap:0.4em; padding:0.6em 1.5em; border:none; text-decoration:none; font-family:inherit; line-height:1.4; text-align:center; cursor:pointer; }
    .nm-timer-wrap { display:flex; gap:12px; justify-content:center; flex-wrap:wrap; }
    .nm-timer-box { display:flex; flex-direction:column; align-items:center; justify-content:center; padding:16px 20px; min-width:60px; }
    .nm-tn { font-size:2em; font-weight:800; line-height:1.1; }
    .nm-timer-label { font-size:0.8em; font-weight:500; margin-top:4px; opacity:0.8; }
    .nm-form { display:flex; flex-direction:column; gap:12px; }
    .nm-form-message { display:none; text-align:center; padding:12px; font-weight:600; }
    .nm-field { display:flex; flex-direction:column; gap:4px; }
    .nm-field-label { font-size:1.17em; font-weight:600; }
    .nm-field-input { padding:8px 12px; border:1px solid #ddd; border-radius:4px; font-size:1em; font-family:inherit; width:100%; box-sizing:border-box; background:#fafafa; color:inherit; direction:inherit; text-align:inherit; }
    .nm-field-input[type="tel"] { direction:inherit; text-align:inherit; }
    .nm-field-option { display:flex; align-items:center; gap:8px; font-size:1em; cursor:pointer; }
    .nm-field-option input[type="checkbox"], .nm-field-option input[type="radio"] { width:18px; height:18px; flex-shrink:0; cursor:pointer; }
    .nm-required { color:#e74c3c; }
    .nm-list { display:flex; flex-direction:column; padding-inline-start:0; margin:0; }
    .nm-list-item { display:flex; align-items:center; gap:8px; }
    .nm-list-icon { display:flex; align-items:center; flex-shrink:0; }
    .nm-separator hr { border:none; display:block; padding:0; }
    .nm-video-play { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; background:rgba(0,0,0,0); border:none; padding:0; cursor:pointer; z-index:2; transition:background 200ms ease-out, opacity 200ms ease-out; }
    @media (hover: hover) {
      .nm-video-play:hover { background:rgba(0,0,0,.15); }
      .nm-video-play:hover .nm-video-play-circle { transform:scale(1.06); background:#fff; }
    }
    .nm-video-play-circle { width:64px; height:64px; border-radius:50%; background:rgba(255,255,255,.95); display:flex; align-items:center; justify-content:center; box-shadow:0 6px 20px rgba(0,0,0,.28); color:#1a2744; transition:transform 180ms ease-out, background 180ms ease-out; }
    .nm-video-play-icon svg { margin-inline-start:3px; }
    .nm-video-pause-icon { display:none; }
    .is-playing .nm-video-play-icon  { display:none; }
    .is-playing .nm-video-pause-icon { display:flex; }
    /* While playing, the overlay is mostly transparent so the video shows
       through. It comes back on hover so the user can pause. */
    .is-playing .nm-video-play { opacity:0; }
    /* Hover only where hovering exists: on touch screens :hover sticks after a
       tap and would leave the pause button over the picture. */
    @media (hover: hover) { .is-playing .nm-video-play:hover { opacity:1; } }
    .is-playing .nm-video-play:focus-visible { opacity:1; }
    /* The browser refused sound and the video is running muted: say so until
       the visitor's first tap turns the sound on. */
    .nm-video-muted { position:absolute; top:10px; inset-inline-start:10px; z-index:3; display:none; align-items:center; justify-content:center; width:40px; height:40px; border-radius:50%; background:rgba(17,26,69,.82); color:#fff; pointer-events:none; }
    .is-muted .nm-video-muted { display:flex; }
    textarea.nm-field-input { resize:vertical; }
    @media (max-width: 1024px) { body { {$tablet_font}font-size: {$tablet['base']}px; } }
    @media (max-width: 768px) {
      body { {$mobile_font}font-size: {$mobile['base']}px; }

    }
{$responsive_css}{$effects_css}{$pin_css}{$late_css}  </style>
{$head_scripts}</head>
<body>
<main>
{$body}
</main>
{$page_scripts}
</body>
</html>
HTML;
}

function nomentor_merge_settings($global, $page, $viewport) {
  $default_sizes = ['xs' => 0.75, 'sm' => 0.875, 'base' => 1, 'lg' => 1.125, 'xl' => 1.25, '2xl' => 1.5, '3xl' => 1.875, '4xl' => 2.25];

  // Chain: desktop → tablet → mobile (each inherits from previous)
  $vp_chain = $viewport === 'desktop' ? ['desktop']
    : ($viewport === 'tablet' ? ['desktop', 'tablet'] : ['desktop', 'tablet', 'mobile']);

  // Resolve a field: walk page chain (most specific first), then global chain
  $resolve = function($key, $fallback) use ($global, $page, $vp_chain) {
    for ($i = count($vp_chain) - 1; $i >= 0; $i--) {
      if (isset($page[$vp_chain[$i]][$key])) return $page[$vp_chain[$i]][$key];
    }
    for ($i = count($vp_chain) - 1; $i >= 0; $i--) {
      if (isset($global[$vp_chain[$i]][$key])) return $global[$vp_chain[$i]][$key];
    }
    return $fallback;
  };

  $sizes = $default_sizes;
  foreach ($vp_chain as $vp) {
    $sizes = array_merge($sizes, $global[$vp]['sizes'] ?? []);
  }
  foreach ($vp_chain as $vp) {
    $sizes = array_merge($sizes, $page[$vp]['sizes'] ?? []);
  }

  return [
    'base' => $resolve('base', 16),
    'fontFamily' => $resolve('fontFamily', ''),
    'sizes' => $sizes,
  ];
}

/** Add a CSS rule to the per-element collector */
function nomentor_add_css($selector, $rules) {
  if (!$rules) return;
  global $_nomentor_element_css;
  $css = is_array($rules) ? implode('; ', $rules) : $rules;
  $_nomentor_element_css[] = "    {$selector} { {$css} }";
}

/**
 * Pinned rows. A row with props.pin stays stuck to the top of the screen while
 * the rows after it scroll underneath; the first later row with
 * props.coverPinned — and every row after that one — slides over it.
 *
 * props.pin is the desktop mode; tablet_pin / mobile_pin override it, like every
 * other per-viewport prop ('' = off, unset = inherit from the larger screen):
 *
 *   top     stuck to the top
 *   side    two columns: the pinned row fills the leading column (right in RTL;
 *           full viewport height, content centred) and the rows up to the
 *           covering row scroll in the other. Desktop only, from 1200px — there
 *           is no room for it below that, so smaller screens inherit it as 'top'.
 *           props.pinSpanAbove pulls that many rows above the pinned row into the
 *           scrolling column, so the split can start higher than the row's own
 *           position. Placement is explicit grid rows because the pinned row has
 *           to span rows it does not sit next to in the document.
 *   corner  out of the page flow, floating as a small window (pinWidth px wide)
 *           in a corner of the screen (pinCorner). Both can be overridden too.
 *
 * Returns the CSS; row classes are left in $_nomentor_row_classes.
 */
function nomentor_viewport_prop($props, $key, $viewport, $default = null) {
  $value = $props[$key] ?? null;
  if ($viewport !== 'desktop') $value = $props['tablet_' . $key] ?? $value;
  if ($viewport === 'mobile')  $value = $props['mobile_' . $key] ?? $value;
  return $value ?? $default;
}

function nomentor_pin_mode($props, $viewport) {
  $mode = nomentor_viewport_prop($props, 'pin', $viewport, '');
  if ($mode === 'side' && $viewport !== 'desktop') return 'top';
  return in_array($mode, ['top', 'side', 'corner'], true) ? $mode : '';
}

function nomentor_pin_corner_css($props, $viewport) {
  $w = max(120, min(800, intval(nomentor_viewport_prop($props, 'pinWidth', $viewport, 0)) ?: 360));
  // Keep its proportion to the screen: on desktop the full width is reached on
  // an 1800px window, on small screens it never takes more than a share of it.
  $share = $viewport === 'desktop' ? round($w / 18, 2) : ($viewport === 'tablet' ? 35 : 45);
  $corner = nomentor_viewport_prop($props, 'pinCorner', $viewport, 'top-right');
  if (!in_array($corner, ['top-right', 'top-left', 'bottom-right', 'bottom-left'], true)) $corner = 'top-right';
  [$y, $x] = explode('-', $corner);
  $gap = $viewport === 'mobile' ? 10 : 20;
  $pos = ($y === 'top' ? "top: {$gap}px; bottom: auto; " : "top: auto; bottom: {$gap}px; ")
       . ($x === 'right' ? "right: {$gap}px; left: auto;" : "right: auto; left: {$gap}px;");
  return "      main > .nm-container.nm-pin { position: fixed; {$pos} z-index: 40; width: min({$w}px, {$share}vw); min-height: 0; margin: 0 !important; padding: 0 !important; background: none !important; }\n"
    . "      .nm-pin .nm-video { max-width: none !important; border-radius: 12px; box-shadow: 0 0 0 3px #fff, 0 14px 36px rgba(17,26,69,.32); }\n"
    . "      .nm-pin .nm-video-play-circle { width: 48px; height: 48px; }\n"
    . "      .nm-pin .nm-video-muted { width: 32px; height: 32px; }\n";
}

function nomentor_pin_layout($rows) {
  global $_nomentor_row_classes;
  $_nomentor_row_classes = [];

  // Only rows that actually render, and only ones we can address by id.
  $visible = [];
  foreach ($rows as $row) {
    if (empty($row['elements']) || !is_array($row['elements']) || empty($row['id'])) continue;
    if (!empty($row['props']['drawer'])) continue;   // out of the page flow
    $visible[] = $row;
  }

  $pin_at = null;
  foreach ($visible as $i => $row) {
    $modes = [];
    foreach (['desktop', 'tablet', 'mobile'] as $vp) $modes[$vp] = nomentor_pin_mode($row['props'] ?? [], $vp);
    if (array_filter($modes)) { $pin_at = $i; break; }
  }
  if ($pin_at === null) return '';

  $pin   = $visible[$pin_at];
  $side  = ($modes['desktop'] === 'side');
  $cover_at = null;
  for ($i = $pin_at + 1; $i < count($visible); $i++) {
    if (!empty($visible[$i]['props']['coverPinned'])) { $cover_at = $i; break; }
  }

  $_nomentor_row_classes[$pin['id']] = ' nm-pin' . ($side ? ' nm-pin-side' : '');
  if ($cover_at !== null) $_nomentor_row_classes[$visible[$cover_at]['id']] = ' nm-cover';

  // A pinned video may never eat the screen: cap its width from the viewport
  // height (the video publishes its ratio and own max width as variables).
  $css  = "    .nm-pin { position: sticky; top: 0; z-index: 20; }\n";
  $css .= "    .nm-pin .nm-video { max-width: min(var(--nm-mw, 100%), calc(46vh * var(--nm-ar, 1.7778))) !important; }\n";
  $css .= "    :where(.nm-cover, .nm-cover ~ .nm-container) { background-color: #fff; }\n";
  $css .= "    .nm-cover, .nm-cover ~ .nm-container { position: relative; z-index: 30; }\n";
  // Too short to share with a pinned row (phone in landscape): let it scroll.
  $css .= "    @media (max-height: 420px) { .nm-pin { position: static; } }\n";

  // The rules above are 'top'; screens with another mode replace them.
  $ranges = [
    'desktop' => '(min-width: 1025px)',
    'tablet'  => '(min-width: 769px) and (max-width: 1024px)',
    'mobile'  => '(max-width: 768px)',
  ];
  foreach ($ranges as $vp => $range) {
    if ($modes[$vp] === 'corner') {
      $css .= "    @media {$range} and (min-height: 421px) {\n" . nomentor_pin_corner_css($pin['props'], $vp) . "    }\n";
    } elseif ($modes[$vp] === '') {
      $css .= "    @media {$range} {\n"
        . "      .nm-pin { position: static; }\n"
        . "      .nm-pin .nm-video { max-width: var(--nm-mw, 100%) !important; }\n"
        . "    }\n";
    }
  }

  if ($side) {
    $above = max(0, intval($pin['props']['pinSpanAbove'] ?? 0));
    $line  = 0;                       // grid row line of the current non-pinned row
    $start = max(1, $pin_at + 1 - $above);
    $cover_line = null;
    $rules = '';
    foreach ($visible as $i => $row) {
      if ($i === $pin_at) continue;
      $line++;
      if ($i === $cover_at) $cover_line = $line;
      $beside = ($line >= $start) && ($cover_line === null);
      $rules .= '      main > .nm-el-' . esc_attr($row['id']) . ' { grid-row: ' . $line . '; grid-column: ' . ($beside ? '2' : '1 / -1') . "; }\n";
    }
    $end = $line + 1;
    $rules .= '      main > .nm-el-' . esc_attr($pin['id']) . ' { grid-row: ' . $start . ' / ' . $end . "; grid-column: 1; align-self: start; height: 100vh; justify-content: center; }\n";
    $css .= "    @media (min-width: 1200px) and (min-height: 421px) {\n"
      . "      main { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }\n"
      . $rules
      . "      .nm-pin-side .nm-video { max-width: min(var(--nm-mw, 100%), calc(78vh * var(--nm-ar, 1.7778))) !important; }\n"
      . "    }\n";
  }
  return $css;
}

function nomentor_drawer_css() {
  global $_nomentor_has_drawer;
  if (empty($_nomentor_has_drawer)) return '';
  return "    main > .nm-container.nm-drawer { position: fixed; inset: 0; z-index: 1000; width: auto; max-width: none; height: 100%; height: 100dvh; margin: 0; overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; outline: none; transform: translateY(100%); visibility: hidden; box-shadow: 0 -16px 48px rgba(0,0,0,.18); transition: transform 420ms cubic-bezier(.16,1,.3,1), visibility 0s linear 420ms; }\n"
    . "    main > .nm-container.nm-drawer.is-open { transform: none; visibility: visible; transition: transform 420ms cubic-bezier(.16,1,.3,1), visibility 0s; }\n"
    . "    :where(.nm-drawer) { background-color: #fff; }\n"
    // Auto margins centre the content when it is shorter than the screen and
    // collapse (instead of clipping the top) when it is taller.
    . "    .nm-drawer > .nm-drawer-close + * { margin-top: auto !important; }\n"
    . "    .nm-drawer > :last-child { margin-bottom: auto !important; }\n"
    . "    .nm-drawer-close { position: sticky; top: 0; z-index: 2; align-self: flex-end; flex-shrink: 0; display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; border: 0; border-radius: 50%; background: rgba(0,0,0,.06); color: inherit; cursor: pointer; transition: background 160ms ease-out; }\n"
    . "    .nm-drawer-close:hover { background: rgba(0,0,0,.12); }\n"
    . "    .nm-drawer-close:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }\n"
    . "    html.nm-drawer-open { overflow: hidden; }\n"
    . "    @media (prefers-reduced-motion: reduce) { main > .nm-container.nm-drawer, main > .nm-container.nm-drawer.is-open { transition: none; } }\n";
}

/**
 * Drawers open from the address: following a link to a drawer (or to an
 * element inside one) pushes its #hash and the drawer shows whenever the hash
 * points into it. That makes the phone's back button close it, and a link that
 * already carries the hash opens the page with the drawer up.
 */
function nomentor_drawer_script() {
  global $_nomentor_has_drawer;
  if (empty($_nomentor_has_drawer)) return '';
  return "<script>(function(){var root=document.documentElement,open=null,pushed=false,last=null;"
    . "function find(h){if(!h||h.length<2)return null;var t=null;try{t=document.getElementById(decodeURIComponent(h.slice(1)));}catch(e){}return t&&t.closest?t.closest('.nm-drawer'):null;}"
    . "function show(d){if(open===d)return;if(open)open.classList.remove('is-open');else last=document.activeElement;open=d;d.classList.add('is-open');root.classList.add('nm-drawer-open');d.scrollTop=0;try{d.focus({preventScroll:true});}catch(e){}}"
    . "function hide(){if(!open)return;open.classList.remove('is-open');root.classList.remove('nm-drawer-open');open=null;if(last&&last.focus){try{last.focus({preventScroll:true});}catch(e){}}}"
    . "function sync(){var d=find(location.hash);if(d)show(d);else hide();}"
    . "function close(){if(pushed){pushed=false;history.back();}else{history.replaceState(null,'',location.pathname+location.search);sync();}}"
    . "document.addEventListener('click',function(e){if(!e.target.closest)return;if(e.target.closest('.nm-drawer-close')){close();return;}var a=e.target.closest('a[href^=\"#\"]');if(!a)return;var h=a.getAttribute('href'),d=find(h);if(!d)return;e.preventDefault();if(location.hash!==h){history.pushState(null,'',h);pushed=true;}sync();});"
    . "document.addEventListener('keydown',function(e){if(open&&e.key==='Escape')close();});"
    . "window.addEventListener('popstate',function(){if(!find(location.hash))pushed=false;sync();});"
    . "window.addEventListener('hashchange',sync);sync();})();</script>\n";
}

function nomentor_accordion_css() {
  global $_nomentor_has_accordion;
  if (empty($_nomentor_has_accordion)) return '';
  return "    :root { interpolate-size: allow-keywords; }\n"
    . "    .nm-accordion { width: 100%; }\n"
    . "    .nm-acc-item { border-bottom: 1px solid var(--nm-acc-line, rgba(0,0,0,.12)); }\n"
    . "    .nm-acc-q { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 18px 2px; cursor: pointer; font-weight: 700; list-style: none; color: var(--nm-acc-q, inherit); }\n"
    . "    .nm-acc-q::-webkit-details-marker { display: none; }\n"
    . "    .nm-acc-q:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; border-radius: 4px; }\n"
    . "    .nm-acc-icon { display: flex; flex-shrink: 0; transition: transform 240ms cubic-bezier(.16,1,.3,1); }\n"
    . "    .nm-acc-item[open] .nm-acc-icon { transform: rotate(180deg); }\n"
    . "    .nm-acc-a { padding: 0 2px 20px; line-height: 1.7; color: var(--nm-acc-a, inherit); }\n"
    // Smooth open/close where the browser can animate to height:auto; an
    // instant toggle everywhere else.
    . "    .nm-acc-item::details-content { block-size: 0; overflow: clip; transition: block-size 280ms cubic-bezier(.16,1,.3,1), content-visibility 280ms allow-discrete; }\n"
    . "    .nm-acc-item[open]::details-content { block-size: auto; }\n"
    . "    @media (prefers-reduced-motion: reduce) { .nm-acc-item::details-content, .nm-acc-icon { transition: none; } }\n";
}

/**
 * Collapsible questions and answers. Native <details>, so it works without
 * script, is keyboard-operable and stays searchable with find-in-page.
 */
function nomentor_render_accordion($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  global $_nomentor_has_accordion;
  $_nomentor_has_accordion = true;
  $a = nomentor_element_attrs($id, $props, 'nm-accordion');
  $style = nomentor_build_style($props, $id);
  foreach (['questionColor' => '--nm-acc-q', 'answerColor' => '--nm-acc-a', 'dividerColor' => '--nm-acc-line'] as $prop => $var) {
    if (!empty($props[$prop])) $style .= ($style ? '; ' : '') . $var . ': ' . esc_attr(nomentor_resolve_color($props[$prop]));
  }
  $style_attr = $style ? " style=\"{$style}\"" : '';
  $inline = ['class' => [], 'style' => []];
  $allowed = ['b' => $inline, 'strong' => $inline, 'i' => $inline, 'em' => $inline, 'u' => $inline, 'br' => [], 'span' => $inline,
    'a' => ['href' => [], 'target' => [], 'rel' => [], 'class' => [], 'style' => []]];
  $chevron = '<span class="nm-acc-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg></span>';
  $html = "<div{$a['id_attr']}{$a['cls_attr']}{$style_attr}>\n";
  foreach (($props['items'] ?? []) as $i => $item) {
    $q = wp_kses($item['question'] ?? '', $allowed);
    $ans = wp_kses($item['answer'] ?? '', $allowed);
    if ($q === '' && $ans === '') continue;
    $open = (!empty($props['openFirst']) && $i === 0) ? ' open' : '';
    $html .= "  <details class=\"nm-acc-item\"{$open}><summary class=\"nm-acc-q\"><span>{$q}</span>{$chevron}</summary><div class=\"nm-acc-a\">{$ans}</div></details>\n";
  }
  return $html . "</div>\n";
}

/**
 * Videos with "pause when the visitor heads to a form" stop as soon as a form
 * field takes focus or a link that jumps to a form is clicked. Scrolling past
 * a form deliberately does nothing: someone only looking is still watching.
 */
function nomentor_video_pause_form_script() {
  global $_nomentor_video_pause_form;
  if (empty($_nomentor_video_pause_form)) return '';
  return "<script>(function(){function pause(){document.documentElement.setAttribute('data-nm-form-intent','');document.querySelectorAll('[data-nm-pause-form] video').forEach(function(v){v.pause();});document.querySelectorAll('[data-nm-pause-form] iframe').forEach(function(f){var s=f.src||'';try{if(s.indexOf('player.vimeo.com')>-1)f.contentWindow.postMessage(JSON.stringify({method:'pause'}),'https://player.vimeo.com');else if(s.indexOf('youtube.com')>-1)f.contentWindow.postMessage(JSON.stringify({event:'command',func:'pauseVideo',args:[]}),'https://www.youtube.com');}catch(e){}});}"
    . "document.addEventListener('focusin',function(e){if(e.target.closest&&e.target.closest('.nm-form'))pause();});"
    . "document.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a[href^=\"#\"]');if(!a)return;var id=a.getAttribute('href').slice(1);var t=id&&document.getElementById(id);if(t&&(t.matches('.nm-form')||t.querySelector('.nm-form')))pause();});"
    . "})();</script>\n";
}

function nomentor_render_row($row) {
  if (empty($row['elements']) || !is_array($row['elements'])) return '';

  $inner = '';
  foreach ($row['elements'] as $element) {
    $inner .= nomentor_render_element($element);
  }

  $id = $row['id'] ?? '';
  $cls = 'nm-container';
  nomentor_collect_visibility($id, $row['props'] ?? []);
  nomentor_collect_responsive_props($id, $row['props'] ?? []);
  if ($id) $cls .= ' nm-el-' . esc_attr($id);
  $cls .= nomentor_extra_classes($row['props'] ?? []);
  global $_nomentor_row_classes;
  if ($id && !empty($_nomentor_row_classes[$id])) $cls .= $_nomentor_row_classes[$id];
  $cls .= nomentor_effect_classes($row['props']['effects'] ?? null);
  nomentor_mark_effects_used($row['props']['effects'] ?? null);
  $row_html_id = esc_attr($row['props']['anchorId'] ?? $id);
  nomentor_apply_effect_speeds($row_html_id, $row['props']['effects'] ?? null, $row['props']['effectSpeeds'] ?? null);

  $style = nomentor_build_row_style($row['props'] ?? [], $id);
  if ($style && $id) {
    nomentor_add_css('.nm-el-' . esc_attr($id), $style);
  }
  $attr = ($style && !$id) ? " style=\"{$style}\"" : '';
  $html_id = esc_attr($row['props']['anchorId'] ?? $id);
  $id_attr = $id ? ' id="' . $html_id . '"' : '';
  if (!empty($row['props']['drawer'])) {
    // A drawer lives outside the page flow: closed until a link to it (or to
    // anything inside it) is followed, then it slides up over the whole screen.
    global $_nomentor_has_drawer;
    $_nomentor_has_drawer = true;
    $cls .= ' nm-drawer';
    $id_attr .= ' role="dialog" aria-modal="true" tabindex="-1"';
    $inner = '<button type="button" class="nm-drawer-close" aria-label="Close">'
      . '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>'
      . '</button>' . $inner;
  }
  $scoped = nomentor_extract_scoped_css($id, $row['props'] ?? [], $row['props']['customCss'] ?? '');
  return $scoped . '<div class="' . $cls . '"' . $id_attr . $attr . '>' . $inner . '</div>' . "\n";
}

function nomentor_collect_visibility($id, $props) {
  if (!$id || empty($props['hideOn'])) return;
  global $_nomentor_hidden_elements;
  $_nomentor_hidden_elements[$id] = $props['hideOn'];
}

/**
 * Resolve a single responsive CSS rule for a given viewport prefix and property.
 * Returns CSS string (e.g. "padding: 10px 20px 10px 20px") or null.
 */
function nomentor_resolve_responsive_rule($props, $vp_prefix, $prop, $css_prop) {
  switch ($prop) {
    case 'padding':
    case 'margin':
      $val = nomentor_resolve_spacing($props, $vp_prefix . $prop);
      return $val ? $css_prop . ': ' . $val : null;

    case 'rowGap':
    case 'colGap':
      $v = $props[$vp_prefix . $prop] ?? null;
      return ($v !== null && $v !== '') ? $css_prop . ': ' . intval($v) . 'px' : null;

    case 'border':
      $b = $props[$vp_prefix . 'border'] ?? null;
      if (!$b || !is_array($b) || empty($b['width']) || ($b['style'] ?? 'none') === 'none') return null;
      return $css_prop . ': ' . intval($b['width']) . 'px ' . esc_attr($b['style']) . ' ' . esc_attr(nomentor_resolve_color($b['color'] ?? '#000'));

    case 'borderRadius':
      $br = $props[$vp_prefix . 'borderRadius'] ?? null;
      if (!$br || !is_array($br)) return null;
      $rv = ($br['topLeft'] ?? 0) . 'px ' . ($br['topRight'] ?? 0) . 'px ' . ($br['bottomRight'] ?? 0) . 'px ' . ($br['bottomLeft'] ?? 0) . 'px';
      return $rv !== '0px 0px 0px 0px' ? $css_prop . ': ' . $rv : null;

    case 'lineHeight':
      $v = $props[$vp_prefix . 'lineHeight'] ?? null;
      return ($v !== null && $v !== '') ? $css_prop . ': ' . esc_attr($v) : null;
  }
  return null;
}

function nomentor_collect_responsive_props($id, $props) {
  if (!$id) return;
  global $_nomentor_responsive_props;

  $viewports = ['desktop' => [], 'tablet' => [], 'mobile' => []];
  $has_any = false;

  // Property mappings: [prop key, css property name]
  $checks = [
    ['padding', 'padding'],
    ['margin', 'margin'],
    ['rowGap', 'row-gap'],
    ['colGap', 'column-gap'],
    ['border', 'border'],
    ['borderRadius', 'border-radius'],
    ['lineHeight', 'line-height'],
  ];

  foreach ($checks as [$prop, $css_prop]) {
    $tablet_val = nomentor_resolve_responsive_rule($props, 'tablet_', $prop, $css_prop);
    $mobile_val = nomentor_resolve_responsive_rule($props, 'mobile_', $prop, $css_prop);
    if (!$tablet_val && !$mobile_val) continue;

    $has_any = true;
    $desktop_val = nomentor_resolve_responsive_rule($props, '', $prop, $css_prop);
    if ($desktop_val) $viewports['desktop'][] = $desktop_val;
    if ($tablet_val) $viewports['tablet'][] = $tablet_val;
    if ($mobile_val) $viewports['mobile'][] = $mobile_val;
  }

  if ($has_any) {
    $_nomentor_responsive_props[$id] = $viewports;
  }
}

/** Check which CSS properties are handled by responsive CSS for this element */
function nomentor_get_responsive_css_props($id) {
  global $_nomentor_responsive_props;
  if (!$id || empty($_nomentor_responsive_props[$id])) return [];
  $props = [];
  foreach ($_nomentor_responsive_props[$id] as $vp => $rules) {
    foreach ($rules as $rule) {
      $prop = explode(':', $rule)[0];
      $props[trim($prop)] = true;
    }
  }
  return $props;
}

/**
 * Apply common style properties shared across row, cell, and element style builders.
 * Handles: responsive skip check, direction, border, padding, margin, customCss.
 */
/**
 * Sanitize and return user-supplied CSS classes from props as a leading-space string,
 * suitable for concatenation into an existing class attribute. Returns '' if none.
 */
function nomentor_extra_classes($props) {
  $cls = trim($props['cssClasses'] ?? '');
  if ($cls === '') return '';
  // Allow only class-name-safe characters; collapse whitespace.
  $cls = preg_replace('/[^a-zA-Z0-9 _-]/', '', $cls);
  $cls = preg_replace('/\s+/', ' ', trim($cls));
  return $cls === '' ? '' : ' ' . esc_attr($cls);
}

function nomentor_apply_common_style(&$parts, $props, $id = '') {
  $skip = nomentor_get_responsive_css_props($id);
  if (!empty($props['direction'])) $parts[] = 'direction: ' . esc_attr($props['direction']);
  if (empty($skip['border']) && empty($skip['border-radius'])) nomentor_apply_border($parts, $props);
  $pad = nomentor_resolve_spacing($props, 'padding');
  $mar = nomentor_resolve_spacing($props, 'margin');
  if (empty($skip['padding']) && $pad) $parts[] = 'padding: ' . $pad;
  if (empty($skip['margin']) && $mar) $parts[] = 'margin: ' . $mar;
  $_ic = nomentor_inline_css($props['customCss'] ?? ''); if ($_ic) $parts[] = $_ic;
}

function nomentor_build_row_style($props, $id = '') {
  $skip = nomentor_get_responsive_css_props($id);
  // If row has hideOn, move display to CSS so visibility rules can override it
  $has_hide = !empty($props['hideOn']);
  if ($has_hide) {
    global $_nomentor_responsive_props;
    if (!isset($_nomentor_responsive_props[$id])) $_nomentor_responsive_props[$id] = ['desktop' => [], 'tablet' => [], 'mobile' => []];
    $_nomentor_responsive_props[$id]['desktop'][] = 'display: flex';
    $_nomentor_responsive_props[$id]['desktop'][] = 'flex-direction: column';
  }
  $parts = $has_hide ? [] : ['display: flex', 'flex-direction: column'];
  if (!empty($props['maxWidth'])) {
    $parts[] = 'width: ' . esc_attr($props['maxWidth']);
    $parts[] = 'max-width: 100%';
    // Auto left/right for centering; top/bottom from user margin if set
    $mar = $props['margin'] ?? null;
    $top = is_array($mar) ? intval($mar['top'] ?? 0) : 0;
    $bot = is_array($mar) ? intval($mar['bottom'] ?? 0) : 0;
    $parts[] = "margin: {$top}px auto {$bot}px auto";
  }
  if (!empty($props['bgColor'])) $parts[] = 'background-color: ' . esc_attr(nomentor_resolve_color($props['bgColor']));
  if (!empty($props['align'])) {
    $align_css = nomentor_align_to_css($props['align']);
    if ($align_css) $parts = array_merge($parts, $align_css);
  }
  if (empty($skip['row-gap']) && !empty($props['rowGap'])) $parts[] = 'row-gap: ' . intval($props['rowGap']) . 'px';
  if (empty($skip['column-gap']) && !empty($props['colGap'])) $parts[] = 'column-gap: ' . intval($props['colGap']) . 'px';

  // Apply common: direction, border, padding, margin, customCss
  // But margin is special when maxWidth is set — skip it
  if (!empty($props['maxWidth'])) {
    // direction
    if (!empty($props['direction'])) $parts[] = 'direction: ' . esc_attr($props['direction']);
    // border (with skip check)
    if (empty($skip['border']) && empty($skip['border-radius'])) nomentor_apply_border($parts, $props);
    // padding (with skip check)
    $pad = nomentor_resolve_spacing($props, 'padding');
    if (empty($skip['padding']) && $pad) $parts[] = 'padding: ' . $pad;
    // margin skipped when maxWidth is set (auto margins already applied)
    $_ic = nomentor_inline_css($props['customCss'] ?? ''); if ($_ic) $parts[] = $_ic;
  } else {
    nomentor_apply_common_style($parts, $props, $id);
  }

  return implode('; ', $parts);
}

function nomentor_align_to_css($align) {
  // flex-direction: column → justify = vertical, align = horizontal
  $map = [
    'top-left'      => ['justify-content: flex-start', 'align-items: flex-start'],
    'top-center'    => ['justify-content: flex-start', 'align-items: center'],
    'top-right'     => ['justify-content: flex-start', 'align-items: flex-end'],
    'middle-left'   => ['justify-content: center', 'align-items: flex-start'],
    'middle-center' => ['justify-content: center', 'align-items: center'],
    'middle-right'  => ['justify-content: center', 'align-items: flex-end'],
    'bottom-left'   => ['justify-content: flex-end', 'align-items: flex-start'],
    'bottom-center' => ['justify-content: flex-end', 'align-items: center'],
    'bottom-right'  => ['justify-content: flex-end', 'align-items: flex-end'],
  ];
  return $map[$align] ?? null;
}

function nomentor_render_element($element) {
  $type = $element['type'] ?? '';
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';

  // Collect visibility rules and responsive overrides
  nomentor_collect_visibility($id, $props);
  nomentor_collect_responsive_props($id, $props);

  switch ($type) {
    case 'heading': $result = nomentor_render_heading($element); break;
    case 'text': $result = nomentor_render_text($element); break;
    case 'image': $result = nomentor_render_image($element); break;
    case 'grid': $result = nomentor_render_grid($element); break;
    case 'button': $result = nomentor_render_button($element); break;
    case 'list': $result = nomentor_render_list($element); break;
    case 'timer': $result = nomentor_render_timer($element); break;
    case 'form': $result = nomentor_render_form($element); break;
    case 'separator': $result = nomentor_render_separator($element); break;
    case 'video': $result = nomentor_render_video($element); break;
    case 'accordion': $result = nomentor_render_accordion($element); break;
    default: return '';
  }

  // Each render_X attaches its own id/class to its outermost tag (anchor
  // linking + responsive class + customCss target). The dispatcher just
  // prepends the scoped customCss <style> block — no extra wrapper div.
  $scoped_css = nomentor_extract_scoped_css($id, $props, $props['customCss'] ?? '');
  return $scoped_css . $result;
}

/**
 * Compute the id attribute (html_id), class string, and convenience id="" /
 * class="" attribute fragments for an element's outermost tag.
 *
 * - html_id   = props.anchorId || elementId   (drives anchor links + customCss)
 * - class    includes "nm-el-{elementId}"    (stable selector for responsive
 *                                             overrides, regardless of anchor)
 *   plus user extras + any element-type class the caller passes in.
 *
 * Returns ['html_id'=>string, 'cls'=>string, 'id_attr'=>string, 'cls_attr'=>string].
 */
function nomentor_element_attrs($id, $props, $extra_classes = '') {
  $extras  = nomentor_extra_classes($props);           // user-supplied cssClasses
  $effects = nomentor_effect_classes($props['effects'] ?? null);
  nomentor_mark_effects_used($props['effects'] ?? null);
  $extra_classes = trim((string) $extra_classes);
  if (!$id) {
    $cls = trim($extra_classes . $extras . $effects);
    return ['html_id' => '', 'cls' => $cls, 'id_attr' => '', 'cls_attr' => $cls ? " class=\"{$cls}\"" : ''];
  }
  $safe_id  = esc_attr($id);
  $html_id  = esc_attr($props['anchorId'] ?? $id);
  $cls      = trim(($extra_classes ? $extra_classes . ' ' : '') . 'nm-el-' . $safe_id . $extras . $effects);
  nomentor_apply_effect_speeds($html_id, $props['effects'] ?? null, $props['effectSpeeds'] ?? null);
  return [
    'html_id'  => $html_id,
    'cls'      => $cls,
    'id_attr'  => " id=\"{$html_id}\"",
    'cls_attr' => " class=\"{$cls}\"",
  ];
}

function nomentor_render_heading($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  $level = $props['level'] ?? 'h2';
  // Allow safe inline formatting (matches what the editor's rich-text lets users
  // apply to headings: bold, underline, italic, line breaks, spans/links).
  $inline_attrs = ['class' => [], 'style' => []];
  $text = wp_kses($props['text'] ?? '', [
    'b' => $inline_attrs, 'strong' => $inline_attrs,
    'i' => $inline_attrs, 'em' => $inline_attrs,
    'u' => $inline_attrs, 'br' => [],
    'mark' => $inline_attrs, 'sub' => $inline_attrs, 'sup' => $inline_attrs, 'small' => $inline_attrs,
    'span' => $inline_attrs,
    'a' => ['href' => [], 'target' => [], 'rel' => [], 'class' => [], 'style' => []],
  ]);
  $allowed = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
  if (!in_array($level, $allowed)) $level = 'h2';
  $style = nomentor_build_style($props, $id);
  // Apply heading size from settings
  global $_nomentor_effective_heading_sizes;
  if (!empty($_nomentor_effective_heading_sizes[$level])) {
    $style = 'font-size: ' . $_nomentor_effective_heading_sizes[$level] . 'em' . ($style ? '; ' . $style : '');
  }
  $a = nomentor_element_attrs($id, $props);
  if ($a['html_id']) {
    if ($style) nomentor_add_css('#' . $a['html_id'], $style);
    return "<{$level}{$a['id_attr']}{$a['cls_attr']}>{$text}</{$level}>\n";
  }
  $attr = $style ? " style=\"{$style}\"" : '';
  return "<{$level}{$attr}{$a['cls_attr']}>{$text}</{$level}>\n";
}

/**
 * If customCss contains nested rules (has '{'), wrap the whole thing in a
 * scope selector and let native CSS nesting (Chrome 112+, Safari 16.4+,
 * Firefox 117+) handle the rest. Examples that all work:
 *   .uline { background: yellow }            -> #id .uline { ... }
 *   &:hover { color: red }                   -> #id:hover { ... }
 *   .uline { position: relative; &:after { content: "" } }
 *                                            -> #id .uline { ... } / #id .uline:after { ... }
 * Vastly simpler and more correct than the previous regex prefixer, which
 * broke when property declarations preceded nested rules.
 */
function nomentor_extract_scoped_css($id, $props, $css) {
  if (!$id || !$css || strpos($css, '{') === false) return '';
  // Element's id is anchorId (defaulting to elementId) — same id its
  // outermost tag now carries, so scope is a single `#id { … }` block and
  // native CSS nesting handles everything else.
  $html_id = esc_attr($props['anchorId'] ?? $id);
  return "<style>\n#{$html_id} {\n{$css}\n}\n</style>\n";
}

/**
 * Check if customCss is simple inline (no nested selectors) or nested.
 * Returns only the inline-safe portion for use in style attributes.
 *
 * Each ';' segment must look like "prop: value" — segments without a colon
 * (i.e. a raw CSS value pasted without a property name) are dropped, since
 * emitting them produces invalid HTML style attributes (the browser parses
 * `style="0 22px 50px"` as nothing at all, and even drops sibling rules
 * that the parser is mid-way through reading).
 */
function nomentor_inline_css($css) {
  if (!$css || strpos($css, '{') !== false) return '';
  $valid = [];
  foreach (explode(';', $css) as $seg) {
    $seg = trim($seg);
    if ($seg === '') continue;
    $colon = strpos($seg, ':');
    if ($colon === false || $colon === 0) continue;
    $prop = trim(substr($seg, 0, $colon));
    $val  = trim(substr($seg, $colon + 1));
    if ($prop === '' || $val === '') continue;
    // Disallow property names that don't look like CSS identifiers.
    if (!preg_match('/^-?[a-zA-Z][a-zA-Z0-9_-]*$/', $prop)) continue;
    $valid[] = "{$prop}: {$val}";
  }
  return $valid ? esc_attr(implode('; ', $valid)) : '';
}

function nomentor_resolve_border($props) {
  $b = $props['border'] ?? null;
  if (!$b || !is_array($b) || empty($b['width']) || ($b['style'] ?? 'none') === 'none') return '';
  return intval($b['width']) . 'px ' . esc_attr($b['style']) . ' ' . esc_attr(nomentor_resolve_color($b['color'] ?? '#000'));
}

function nomentor_resolve_border_radius($props) {
  $r = $props['borderRadius'] ?? null;
  if (!$r || !is_array($r)) return '';
  $tl = intval($r['topLeft'] ?? 0);
  $tr = intval($r['topRight'] ?? 0);
  $br = intval($r['bottomRight'] ?? 0);
  $bl = intval($r['bottomLeft'] ?? 0);
  if (!$tl && !$tr && !$br && !$bl) return '';
  return "{$tl}px {$tr}px {$br}px {$bl}px";
}

function nomentor_apply_border(&$parts, $props) {
  $border = nomentor_resolve_border($props);
  $radius = nomentor_resolve_border_radius($props);
  if ($border) $parts[] = 'border: ' . $border;
  if ($radius) $parts[] = 'border-radius: ' . $radius;
  $shadow = nomentor_shadow_to_css($props['boxShadow'] ?? null);
  if ($shadow) $parts[] = 'box-shadow: ' . $shadow;
}

function nomentor_shadow_to_css($s) {
  if (!$s || !is_array($s)) return '';
  $x = intval($s['x'] ?? 0);
  $y = intval($s['y'] ?? 0);
  $blur = intval($s['blur'] ?? 0);
  $spread = intval($s['spread'] ?? 0);
  if (!$x && !$y && !$blur && !$spread) return '';
  $color = esc_attr(nomentor_resolve_color($s['color'] ?? 'rgba(0,0,0,0.1)'));
  $inset = !empty($s['inset']) ? 'inset ' : '';
  return "{$inset}{$x}px {$y}px {$blur}px {$spread}px {$color}";
}

function nomentor_resolve_spacing($props, $prop) {
  $val = $props[$prop] ?? null;
  if ($val === null || $val === '') return '';
  if (is_string($val)) return esc_attr($val);
  if (is_array($val)) {
    $t = intval($val['top'] ?? 0);
    $r = intval($val['right'] ?? 0);
    $b = intval($val['bottom'] ?? 0);
    $l = intval($val['left'] ?? 0);
    return "{$t}px {$r}px {$b}px {$l}px";
  }
  return '';
}

function nomentor_build_style($props, $id = '') {
  static $default_sizes = [
    'xs' => 0.75, 'sm' => 0.875, 'base' => 1, 'lg' => 1.125,
    'xl' => 1.25, '2xl' => 1.5, '3xl' => 1.875, '4xl' => 2.25,
  ];
  $parts = [];
  if (!empty($props['color'])) $parts[] = 'color: ' . esc_attr(nomentor_resolve_color($props['color']));
  if (!empty($props['fontSize']) && isset($default_sizes[$props['fontSize']])) {
    global $_nomentor_effective_sizes;
    $em = $_nomentor_effective_sizes[$props['fontSize']] ?? $default_sizes[$props['fontSize']];
    $parts[] = 'font-size: ' . $em . 'em';
  }
  if (!empty($props['textAlign'])) $parts[] = 'text-align: ' . esc_attr($props['textAlign']);
  $skip = nomentor_get_responsive_css_props($id);
  if (empty($skip['line-height']) && !empty($props['lineHeight'])) {
    $parts[] = 'line-height: ' . esc_attr($props['lineHeight']);
  }
  nomentor_apply_common_style($parts, $props, $id);
  return implode('; ', $parts);
}

function nomentor_render_text($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  // Expand shortcodes first (their output may contain HTML such as a price
  // box), then sanitize the final markup. Running kses first would mangle any
  // HTML embedded inside a shortcode's attributes (e.g. a format="<span ...>").
  $text = wp_kses_post(do_shortcode($props['text'] ?? ''));
  $style = nomentor_build_style($props, $id);
  $a = nomentor_element_attrs($id, $props);
  if ($a['html_id']) {
    if ($style) nomentor_add_css('#' . $a['html_id'], $style);
    return "<div{$a['id_attr']}{$a['cls_attr']}>{$text}</div>\n";
  }
  $attr = $style ? " style=\"{$style}\"" : '';
  return "<div{$attr}{$a['cls_attr']}>{$text}</div>\n";
}

function nomentor_render_image($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  $src = esc_url($props['src'] ?? '');
  $alt = esc_attr($props['alt'] ?? '');
  if (empty($src)) return '';

  // All styling (dimensions, margin, padding, border, customCss) goes inline
  // on the <img> itself — <picture> is display:inline by default, so styles
  // applied to it have no visual effect when the img is WebP-wrapped.
  $style_parts = [];
  if (!empty($props['width'])) $style_parts[] = 'width: ' . esc_attr($props['width']);
  if (!empty($props['height'])) $style_parts[] = 'height: ' . esc_attr($props['height']);
  nomentor_apply_common_style($style_parts, $props, $id);
  $img_style = $style_parts ? ' style="' . implode('; ', $style_parts) . '"' : '';

  // <picture> (when WebP) carries the element id+class; the <img> picks up
  // the same id+class for anchor/customCss/responsive selectors and also
  // gets a "nm-img-{id}" extra class for legacy responsive hooks.
  $a     = nomentor_element_attrs($id, $props);
  $a_img = nomentor_element_attrs($id, $props, $id ? 'nm-img-' . esc_attr($id) : '');

  // Collect responsive overrides
  if ($id) {
    global $_nomentor_responsive_images;
    if (!isset($_nomentor_responsive_images)) $_nomentor_responsive_images = [];

    $tablet_w = $props['tabletWidth'] ?? '';
    $tablet_h = $props['tabletHeight'] ?? '';
    $mobile_w = $props['mobileWidth'] ?? '';
    $mobile_h = $props['mobileHeight'] ?? '';

    if ($tablet_w || $tablet_h || $mobile_w || $mobile_h) {
      $_nomentor_responsive_images[$id] = [
        'tablet' => array_filter(['width' => $tablet_w, 'height' => $tablet_h]),
        'mobile' => array_filter(['width' => $mobile_w, 'height' => $mobile_h]),
      ];
    }
  }

  // Try WebP conversion
  global $_nomentor_current_slug;
  $webp = $_nomentor_current_slug ? nomentor_maybe_convert_to_webp($props['src'] ?? '', $_nomentor_current_slug) : null;

  if ($webp) {
    // picture owns the id (anchor + customCss target); img keeps the extra
    // legacy class only, no id (browsers reject duplicate ids on the page).
    $img_cls_only = $a_img['cls'] ? " class=\"{$a_img['cls']}\"" : '';
    return "<picture{$a['id_attr']}{$a['cls_attr']}>\n  <source srcset=\"{$webp}\" type=\"image/webp\">\n  <img src=\"{$src}\" alt=\"{$alt}\"{$img_cls_only}{$img_style} loading=\"lazy\">\n</picture>\n";
  }
  // No webp wrapper — id+class+style all on the img.
  // An animated image can wait for the visitor: it plays (and loops) while on
  // screen and goes back to its first frame once scrolled away.
  $play = '';
  if (!empty($props['playInView'])) {
    global $_nomentor_has_play_in_view;
    $_nomentor_has_play_in_view = true;
    $play = ' data-nm-play-in-view';
  }
  return "<img src=\"{$src}\" alt=\"{$alt}\"{$a_img['id_attr']}{$a_img['cls_attr']}{$img_style}{$play} loading=\"lazy\">\n";
}

/**
 * Turn a YouTube / Vimeo watch URL (or a raw embed URL) into an embeddable
 * iframe src. Returns '' for empty input, or the original URL if it doesn't
 * match a known provider (assumed to already be an embed src).
 */
function nomentor_video_embed_src($url) {
  $url = trim((string) $url);
  if ($url === '') return '';
  if (preg_match('~(?:youtube\.com/(?:watch\?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{6,})~i', $url, $m)) {
    return 'https://www.youtube.com/embed/' . $m[1];
  }
  if (preg_match('~vimeo\.com/(?:video/)?(\d+)(?:[/?]([A-Za-z0-9]+))?~i', $url, $m)) {
    $src = 'https://player.vimeo.com/video/' . $m[1];
    if (!empty($m[2])) $src .= '?h=' . $m[2];
    return $src;
  }
  return $url;
}

/**
 * A link straight to a video file or stream (MP4/WebM/MOV, an HLS .m3u8
 * playlist, or Vimeo's "video file links") rather than a player page. These
 * play in a native <video> on the page itself, which is what lets a tap
 * anywhere on the page start them with sound: a tap outside a provider's
 * iframe never counts as a gesture inside it on iOS.
 */
function nomentor_video_is_file($url) {
  $url = trim((string) $url);
  if ($url === '') return false;
  if (preg_match('~\.(mp4|m4v|webm|mov|m3u8)(\?|#|$)~i', $url)) return true;
  return (bool) preg_match('~player\.vimeo\.com/(progressive_redirect|external)/~i', $url);
}

function nomentor_video_is_hls($url) {
  return (bool) preg_match('~\.m3u8(\?|#|$)~i', trim((string) $url));
}

function nomentor_render_video($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  $embed = nomentor_video_embed_src($props['url'] ?? '');
  if ($embed === '') return '';

  // Aspect ratio "W:H" → bottom padding percentage for the responsive box.
  $ar = $props['aspectRatio'] ?? '16:9';
  $rp = array_map('floatval', explode(':', $ar) + [9 => 9]);
  $w = $rp[0] ?? 16; $h = $rp[1] ?? 9;
  $pct = ($w > 0) ? round($h / $w * 100, 4) : 56.25;

  // Both YouTube and Vimeo accept these query params. Muted is hard-coupled
  // to autoplay because browsers reliably block sound-on autoplay — letting
  // the user toggle it produces silently broken pages.
  $qs = [];
  if (!empty($props['autoplay'])) { $qs[] = 'autoplay=1'; $qs[] = 'muted=1'; }
  if (!empty($props['hideControls'])) { $qs[] = 'controls=0'; }
  if ($qs) { $embed .= (strpos($embed, '?') !== false ? '&' : '?') . implode('&', $qs); }

  $hide_controls = !empty($props['hideControls']);
  // Autoplay delay only applies when the iframe loads itself (no overlay).
  $delay = (!empty($props['autoplay']) && !$hide_controls) ? floatval($props['autoplayDelay'] ?? 0) : 0;

  // Outer wrapper carries common styling (margin/padding/border/maxWidth).
  // It must declare its own width — when this div is a flex-column child
  // (rows + cells are display:flex), margin-inline:auto silently disables
  // align-items:stretch, so without width:100% the wrapper collapses to
  // zero content-width and the aspect-ratio padding has nothing to compute
  // against, hiding the video entirely.
  $a = nomentor_element_attrs($id, $props, 'nm-video');
  $html_id = $a['html_id'];
  $outer = nomentor_build_style($props, $id);
  $outer .= ($outer ? '; ' : '') . 'width: 100%';
  $mw = $props['maxWidth'] ?? '';
  if ($mw !== '') $outer .= '; max-width: ' . esc_attr($mw) . '; margin-inline: auto; --nm-mw: ' . esc_attr($mw);
  // Ratio as a number, so a pinned row can size the video from viewport height.
  $outer .= '; --nm-ar: ' . ($h > 0 ? round($w / $h, 4) : 1.7778);
  $pause_form = !empty($props['pauseOnForm']);
  if ($pause_form) {
    global $_nomentor_video_pause_form;
    $_nomentor_video_pause_form = true;
    // YouTube only obeys postMessage commands with its JS API switched on.
    if (strpos($embed, 'youtube.com') !== false && strpos($embed, 'enablejsapi=1') === false) {
      $embed .= (strpos($embed, '?') !== false ? '&' : '?') . 'enablejsapi=1';
    }
  }
  $radius = !empty($props['borderRadius']) ? 'border-radius:' . intval($props['borderRadius']) . 'px;overflow:hidden;' : '';
  $outer_attr = $outer ? " style=\"{$outer}\"" : '';

  $box = "position:relative;width:100%;height:0;padding-bottom:{$pct}%;{$radius}";
  $iframe_style = 'position:absolute;top:0;left:0;width:100%;height:100%;border:0;';

  $overlay = '';
  $script  = '';
  $auto_sound = !empty($props['autoplaySound']);
  $play_overlay = '<button type="button" class="nm-video-play" aria-label="Play video">'
    . '<span class="nm-video-play-circle nm-video-play-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg></span>'
    . '<span class="nm-video-play-circle nm-video-pause-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="6" y="5" width="4" height="14" rx="1"/><rect x="14" y="5" width="4" height="14" rx="1"/></svg></span>'
    . '</button>';
  $file_url = trim((string) ($props['url'] ?? ''));
  $native   = nomentor_video_is_file($file_url);
  if ($native) {
    // Native playback. Sound is never traded away: play() is always asked for
    // with sound, and when the browser refuses, the video simply waits for the
    // visitor's first tap instead of running silently (the "autoplay" prop is
    // the one explicit, muted exception).
    $muted_auto = !empty($props['autoplay']) && !$auto_sound;
    $is_hls = nomentor_video_is_hls($file_url);
    $vattrs = 'playsinline preload="metadata"';
    if (!$hide_controls) $vattrs .= ' controls';
    if ($muted_auto) $vattrs .= ' autoplay muted';
    if (!empty($props['poster'])) $vattrs .= ' poster="' . esc_url($props['poster']) . '"';
    $vattrs .= $is_hls ? ' data-nm-hls="' . esc_url($file_url) . '"' : ' src="' . esc_url($file_url) . '"';
    $iframe = '<video ' . $vattrs . ' style="' . $iframe_style . 'background:#000;object-fit:contain;"></video>';
    if ($hide_controls) $overlay = $play_overlay;
    if ($html_id) {
      $auto_js = $auto_sound ? 'true' : 'false';
      $keep_js = $muted_auto ? 'true' : 'false';
      $script  = "<script>(function(){var el=document.getElementById('" . esc_js($html_id) . "');if(!el)return;var v=el.querySelector('video'),btn=el.querySelector('.nm-video-play');if(!v)return;var started=false,auto={$auto_js},keepMuted={$keep_js},hls=v.getAttribute('data-nm-hls');"
        . "function setPlaying(p){if(p){started=true;unbind();}el.classList.toggle('is-playing',p);if(btn)btn.setAttribute('aria-label',p?'Pause video':'Play video');}"
        . "v.addEventListener('play',function(){setPlaying(true);});v.addEventListener('pause',function(){setPlaying(false);});v.addEventListener('ended',function(){setPlaying(false);});"
        . "function play(){if(!keepMuted)v.muted=false;try{var r=v.play();if(r&&r.catch)r.catch(function(){});}catch(e){}}"
        . "function tryStart(e){if(started||document.documentElement.hasAttribute('data-nm-form-intent'))return;var t=e&&e.target;if(t&&t.closest&&t.closest('.nm-form,a[href^=\"#\"],.nm-video'))return;play();}"
        . "var evs=['click','touchend','keydown','scroll'];function unbind(){evs.forEach(function(n){window.removeEventListener(n,tryStart,true);});}"
        . "function ready(){if(!auto)return;evs.forEach(function(n){window.addEventListener(n,tryStart,{capture:true,passive:true});});tryStart();}"
        . "function attach(){if(!hls){ready();return;}if(v.canPlayType('application/vnd.apple.mpegurl')){v.src=hls;ready();return;}function go(){if(window.Hls&&Hls.isSupported()){var h=new Hls();h.loadSource(hls);h.attachMedia(v);}ready();}if(window.Hls){go();return;}var s=document.getElementById('nm-hls-sdk');if(s){s.addEventListener('load',go);return;}s=document.createElement('script');s.id='nm-hls-sdk';s.src='https://cdn.jsdelivr.net/npm/hls.js@1/dist/hls.min.js';s.onload=go;document.head.appendChild(s);}"
        . "attach();if(btn)btn.addEventListener('click',function(){if(v.paused)play();else v.pause();});})();</script>\n";
    }
  } elseif (($hide_controls || $auto_sound) && $html_id) {
    // Controls are hidden, but the iframe by itself doesn't respond to
    // clicks for play/pause. Load the provider's JS API on demand and use
    // it to toggle playback when the overlay is clicked. Initial state:
    // the iframe loads its poster (no autoplay); the centered play button
    // sits on top and becomes a pause icon while playing.
    $is_youtube = strpos($embed, 'youtube.com') !== false;
    if ($is_youtube && strpos($embed, 'enablejsapi=1') === false) {
      // YouTube requires enablejsapi=1 for postMessage-based control.
      $embed .= (strpos($embed, '?') !== false ? '&' : '?') . 'enablejsapi=1';
    }
    $iframe = '<iframe src="' . esc_url($embed) . '" loading="lazy" allow="autoplay; fullscreen; picture-in-picture; encrypted-media" allowfullscreen '
      . 'style="' . $iframe_style . '"></iframe>';
    if ($hide_controls) $overlay = $play_overlay;
    $provider = $is_youtube ? 'youtube' : 'vimeo';
    // autoplaySound: browsers refuse sound-on autoplay until the visitor has
    // interacted, so try once when the player is ready and again on the first
    // click, tap, key press or scroll (a scroll rarely counts, but costs
    // nothing to try). It never starts a video the visitor already started or
    // one they walked away from towards a form. A player that is refused sound
    // starts muted instead (Vimeo does this by itself); that counts as not
    // started yet: the first real tap turns the sound on and rewinds to the
    // beginning, since nothing was heard so far. The muted state is re-read
    // while the first seconds play, because a browser may mute the player
    // only after it has already announced that it is playing.
    $auto_js = $auto_sound ? 'true' : 'false';
    $script  = "<script>(function(){var el=document.getElementById('" . esc_js($html_id) . "');if(!el)return;var btn=el.querySelector('.nm-video-play'),iframe=el.querySelector('iframe');if(!iframe)return;var provider='" . $provider . "',player=null,playing=false,started=false,silent=false,confirmed=false,rewound=false,auto={$auto_js};"
      . "function setSilent(m){silent=m;el.classList.toggle('is-muted',m);}"
      . "function gotMuted(m,settled){setSilent(!!m);if(!m&&settled){confirmed=true;unbind();}}"
      . "function checkSilent(settled){if(confirmed)return;if(provider==='vimeo'){player.getMuted().then(function(m){gotMuted(m,settled);}).catch(function(){});}else{gotMuted(player.isMuted&&player.isMuted(),settled);}}"
      . "function unmute(){var back=!rewound;rewound=true;if(provider==='vimeo'){player.setMuted(false);player.setVolume(1);if(back)player.setCurrentTime(0);}else{player.unMute();if(back)player.seekTo(0,true);}setSilent(false);play();}"
      . "function setPlaying(p){playing=p;if(p){started=true;if(auto){checkSilent(false);if(provider!=='vimeo')setTimeout(function(){checkSilent(true);},1500);}}el.classList.toggle('is-playing',p);if(btn)btn.setAttribute('aria-label',p?'Pause video':'Play video');}"
      . "function loadSDK(cb){if(provider==='vimeo'){if(window.Vimeo&&window.Vimeo.Player){cb();return;}var ex=document.getElementById('nm-vimeo-sdk');if(ex){ex.addEventListener('load',cb);return;}var s=document.createElement('script');s.id='nm-vimeo-sdk';s.src='https://player.vimeo.com/api/player.js';s.onload=cb;document.head.appendChild(s);}else{if(window.YT&&window.YT.Player){cb();return;}var prev=window.onYouTubeIframeAPIReady;window.onYouTubeIframeAPIReady=function(){if(prev)prev();cb();};if(!document.getElementById('nm-yt-sdk')){var s=document.createElement('script');s.id='nm-yt-sdk';s.src='https://www.youtube.com/iframe_api';document.head.appendChild(s);}}}"
      . "function play(){try{var r=provider==='vimeo'?player.play():player.playVideo();if(r&&r.catch)r.catch(function(){});}catch(e){}}"
      . "function tryStart(e){if(!player||document.documentElement.hasAttribute('data-nm-form-intent'))return;var t=e&&e.target;if(t&&t.closest&&t.closest('.nm-form,a[href^=\"#\"],.nm-video-play'))return;if(silent){if(e&&e.type!=='scroll')unmute();return;}if(!started)play();}"
      . "var evs=['click','touchend','keydown','scroll'];function unbind(){evs.forEach(function(n){window.removeEventListener(n,tryStart,true);});}"
      . "function ready(){if(!auto)return;evs.forEach(function(n){window.addEventListener(n,tryStart,{capture:true,passive:true});});tryStart();}"
      . "function init(){if(provider==='vimeo'){player=new Vimeo.Player(iframe);player.on('play',function(){setPlaying(true);});player.on('pause',function(){setPlaying(false);});player.on('ended',function(){setPlaying(false);});if(auto)player.on('timeupdate',function(d){if(!confirmed)checkSilent(d&&d.seconds>=1.5);});player.ready().then(ready);}else{player=new YT.Player(iframe,{events:{onReady:ready,onStateChange:function(e){if(e.data===1)setPlaying(true);else if(e.data===2||e.data===0)setPlaying(false);}}});}}"
      . "loadSDK(init);if(btn)btn.addEventListener('click',function(){if(!player)return;if(silent){unmute();return;}if(playing){provider==='vimeo'?player.pause():player.pauseVideo();}else{play();}});})();</script>\n";
  } elseif ($delay > 0 && $html_id) {
    $iframe = '<iframe data-nm-src="' . esc_url($embed) . '" loading="lazy" allow="autoplay; fullscreen; picture-in-picture; encrypted-media" allowfullscreen '
      . 'style="' . $iframe_style . '"></iframe>';
    $ms = intval(round($delay * 1000));
    $script = "<script>(function(){var el=document.querySelector('#" . esc_js($html_id) . " iframe[data-nm-src]');if(!el)return;setTimeout(function(){el.src=el.getAttribute('data-nm-src');el.removeAttribute('data-nm-src');},{$ms});})();</script>\n";
  } else {
    $iframe = '<iframe src="' . esc_url($embed) . '" loading="lazy" allow="autoplay; fullscreen; picture-in-picture; encrypted-media" allowfullscreen '
      . 'style="' . $iframe_style . '"></iframe>';
  }

  $pause_attr = $pause_form ? ' data-nm-pause-form' : '';
  if ($auto_sound && !$native) {
    $overlay .= '<span class="nm-video-muted" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H2v6h4l5 4V5z"/><line x1="22" y1="9" x2="16" y2="15"/><line x1="16" y1="9" x2="22" y2="15"/></svg></span>';
  }
  return "<div{$a['id_attr']}{$a['cls_attr']}{$pause_attr}{$outer_attr}>\n  <div style=\"{$box}\">{$iframe}{$overlay}</div>\n</div>\n{$script}";
}

function nomentor_render_grid($element) {
  $cols = intval($element['props']['columns'] ?? 2);
  $children = $element['children'] ?? [];

  $cells = '';
  foreach ($children as $cell) {
    $cellContent = '';
    if (!empty($cell['elements']) && is_array($cell['elements'])) {
      foreach ($cell['elements'] as $el) {
        $cellContent .= nomentor_render_element($el);
      }
    }
    $cell_id = $cell['id'] ?? '';
    nomentor_collect_visibility($cell_id, $cell['props'] ?? []);
    $cell_cls = 'nm-cell';
    if ($cell_id) $cell_cls .= ' nm-cell-' . esc_attr($cell_id);
    if ($cell_id && !empty($cell['props']['hideOn'])) $cell_cls .= ' nm-el-' . esc_attr($cell_id);
    $cell_cls .= nomentor_extra_classes($cell['props'] ?? []);
    $cell_style = nomentor_build_cell_style($cell['props'] ?? []);
    if ($cell_style && $cell_id) {
      nomentor_add_css('.nm-cell-' . esc_attr($cell_id), $cell_style);
    }
    $cell_attr = ($cell_style && !$cell_id) ? " style=\"{$cell_style}\"" : '';
    $cells .= '<div class="' . $cell_cls . '"' . $cell_attr . '>' . $cellContent . '</div>' . "\n";
  }

  $grid_id = $element['id'] ?? '';
  $gprops = $element['props'] ?? [];
  $a = nomentor_element_attrs($grid_id, $gprops, 'nm-grid');
  $html_id = $a['html_id'];
  $grid_parts = [];
  if (!empty($gprops['maxWidth'])) { $grid_parts[] = 'width: ' . esc_attr($gprops['maxWidth']); $grid_parts[] = 'max-width: 100%'; $grid_parts[] = 'margin-left: auto'; $grid_parts[] = 'margin-right: auto'; }
  if (!empty($gprops['rowGap'])) $grid_parts[] = 'row-gap: ' . intval($gprops['rowGap']) . 'px';
  if (!empty($gprops['colGap'])) $grid_parts[] = 'column-gap: ' . intval($gprops['colGap']) . 'px';
  // Apply common: direction, border, padding, margin, customCss
  nomentor_apply_common_style($grid_parts, $gprops, $grid_id);
  if ($grid_parts && $html_id) nomentor_add_css('#' . $html_id, $grid_parts);
  // Put grid-template-columns in CSS so mobile 1fr override works without !important.
  // Keyed by original element id so the emitted selector "#id, .nm-el-id" matches
  // via the .nm-el-{id} class even when anchorId overrides the html id attribute.
  global $_nomentor_responsive_props;
  if ($grid_id) {
    if (!isset($_nomentor_responsive_props[$grid_id])) $_nomentor_responsive_props[$grid_id] = ['desktop' => [], 'tablet' => [], 'mobile' => []];
    $_nomentor_responsive_props[$grid_id]['desktop'][] = 'grid-template-columns: repeat(' . $cols . ', 1fr)';
    $_nomentor_responsive_props[$grid_id]['mobile'][] = 'grid-template-columns: 1fr';
  }
  return '<div' . $a['id_attr'] . $a['cls_attr'] . '>' . "\n" . $cells . '</div>' . "\n";
}

function nomentor_build_cell_style($props) {
  $parts = [];
  if (!empty($props['align'])) {
    $align_css = nomentor_align_to_css($props['align']);
    if ($align_css) $parts = array_merge($parts, $align_css);
  }
  if (!empty($props['rowGap'])) $parts[] = 'row-gap: ' . intval($props['rowGap']) . 'px';
  if (!empty($props['colGap'])) $parts[] = 'column-gap: ' . intval($props['colGap']) . 'px';
  nomentor_apply_common_style($parts, $props);
  return implode('; ', $parts);
}

function nomentor_render_button($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  $text = esc_html($props['text'] ?? 'Button');
  $url = esc_url($props['url'] ?? '#');
  $new_tab = !empty($props['newTab']) ? ' target="_blank" rel="noopener noreferrer"' : '';
  $extra_cls = nomentor_extra_classes($props);

  static $default_sizes = [
    'xs' => 0.75, 'sm' => 0.875, 'base' => 1, 'lg' => 1.125,
    'xl' => 1.25, '2xl' => 1.5, '3xl' => 1.875, '4xl' => 2.25,
  ];

  $has_icon = !empty($props['icon']);
  $a = nomentor_element_attrs($id, $props, 'nm-btn');
  $btn_id = $a['html_id']; // for in-script lookups; same id the element carries
  $parts = [
    'background-color: ' . esc_attr(nomentor_resolve_color($props['bgColor'] ?? '#4a90d9')),
    'color: ' . esc_attr(nomentor_resolve_color($props['color'] ?? '#ffffff')),
    'border-radius: ' . intval($props['borderRadius'] ?? 6) . 'px',
  ];
  if (!empty($props['fullWidth'])) $parts[] = 'display: flex';

  if (!empty($props['fullWidth'])) $parts[] = 'width: 100%';
  else $parts[] = 'width: fit-content';

  if (!empty($props['fontSize']) && isset($default_sizes[$props['fontSize']])) {
    global $_nomentor_effective_sizes;
    $em = $_nomentor_effective_sizes[$props['fontSize']] ?? $default_sizes[$props['fontSize']];
    $parts[] = 'font-size: ' . $em . 'em';
  }

  if (!empty($props['textAlign'])) $parts[] = 'text-align: ' . esc_attr($props['textAlign']);
  if (!empty($props['direction'])) $parts[] = 'direction: ' . esc_attr($props['direction']);
  nomentor_apply_border($parts, $props);

  $pad = nomentor_resolve_spacing($props, 'padding');
  $mar = nomentor_resolve_spacing($props, 'margin');
  if ($pad) $parts[] = 'padding: ' . $pad;
  if ($mar) $parts[] = 'margin: ' . $mar;

  $_ic = nomentor_inline_css($props['customCss'] ?? ''); if ($_ic) $parts[] = $_ic;

  if ($btn_id) nomentor_add_css('#' . $btn_id, $parts);

  // Build inner content with optional icon
  $icon_svg = '';
  if ($has_icon) {
    $icon_svg = nomentor_get_icon_svg($props['icon'], '1em');
  }
  $pos = $props['iconPosition'] ?? 'before';
  $inner = '';
  if ($has_icon && $pos === 'before') $inner .= $icon_svg;
  if ($text) $inner .= "<span class=\"nm-btn-text\">{$text}</span>";
  if ($has_icon && $pos === 'after') $inner .= $icon_svg;
  if (!$text && !$has_icon) $inner = '<span class="nm-btn-text">Button</span>';
  $inner .= '<span class="nm-btn-spinner" style="display:none">⏳</span>';

  $action = $props['action'] ?? 'link';

  if ($action === 'submitForm') {
    $form_target = esc_attr($props['formTarget'] ?? '');
    $callback = $props['callbackFn'] ?? '';
    // callbackFn is admin-authored JS expression injected into a <script>; output
    // raw (like customCss). esc_attr would corrupt arrows (=>) and quotes.
    $callback_js = $callback !== '' ? $callback : 'null';
    $after = esc_attr($props['afterSubmit'] ?? 'message');
    $success_msg = esc_attr($props['successMessage'] ?? 'Thank you!');
    $redirect_url = esc_url($props['redirectUrl'] ?? '');

    return "<button{$a['id_attr']} type=\"button\"{$a['cls_attr']}>{$inner}</button>\n"
      . "<script>\n(function(){\n"
      . "var btn=document.getElementById('{$btn_id}');if(!btn)return;\n"
      . "var cb={$callback_js}||null;\n"
      . "var after='{$after}',successMsg='{$success_msg}',redirectUrl='{$redirect_url}';\n"
      . "\nbtn.addEventListener('click',async function(){\n"
      . "  var form='{$form_target}'?(document.getElementById('{$form_target}')||document.getElementById('nm-form-{$form_target}')):btn.closest('form');\n"
      . "  if(!form||!form._nmValidate)return;\n"
      . "  var data=await form._nmValidate();\n"
      . "  if(!data)return;\n"
      . "  var msgEl=form.querySelector('.nm-form-message');\n"
      . "  var txt=btn.querySelector('.nm-btn-text'),spin=btn.querySelector('.nm-btn-spinner');\n"
      . "  btn.disabled=true;if(txt)txt.style.opacity='0.3';if(spin)spin.style.display='inline';\n"
      . "  var done=function(msg){\n"
      . "    btn.disabled=false;if(txt)txt.style.opacity='1';if(spin)spin.style.display='none';\n"
      . "    if(after==='redirect'&&redirectUrl){window.location.href=redirectUrl;return;}\n"
      . "    if(msgEl){msgEl.textContent=msg||successMsg;msgEl.style.display='block';msgEl.style.color='#2ecc71';}\n"
      . "  };\n"
      . "  var fail=function(msg){\n"
      . "    btn.disabled=false;if(txt)txt.style.opacity='1';if(spin)spin.style.display='none';\n"
      . "    if(msgEl){msgEl.textContent=msg||'Error';msgEl.style.display='block';msgEl.style.color='#e74c3c';}\n"
      . "  };\n"
      . "  if(cb&&typeof cb==='function'){try{var r=await cb(data,form);done(r);}catch(e){fail(e.message||'Error');}}\n"
      . "  else{done();}\n"
      . "});\n"
      . "})();\n</script>\n";
  }

  if ($action === 'redirect') {
    $redirect_url = esc_url($props['redirectUrl'] ?? '#');
    return "<a{$a['id_attr']} href=\"{$redirect_url}\"{$a['cls_attr']}>{$inner}</a>\n";
  }

  if ($action === 'showMessage') {
    $msg = esc_attr($props['successMessage'] ?? 'Thank you!');
    return "<button{$a['id_attr']} type=\"button\"{$a['cls_attr']} onclick=\"this.outerHTML='<div style=\\'text-align:center;padding:12px;font-weight:600;color:#2ecc71\\'>{$msg}</div>'\">{$inner}</button>\n";
  }

  // Default: link
  return "<a{$a['id_attr']} href=\"{$url}\"{$new_tab}{$a['cls_attr']}>{$inner}</a>\n";
}

function nomentor_render_timer($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  $target = $props['targetDate'] ?? '';
  $has_target = $target !== '';

  $tz = esc_attr($props['timezone'] ?? 'UTC');
  $bg = esc_attr(nomentor_resolve_color($props['bgColor'] ?? '#eef2f7'));
  $color = esc_attr(nomentor_resolve_color($props['color'] ?? '#1a2744'));
  $radius = intval($props['borderRadius'] ?? 12);
  $labels = [
    esc_html($props['labelDays'] ?? 'Days'),
    esc_html($props['labelHours'] ?? 'Hours'),
    esc_html($props['labelMinutes'] ?? 'Minutes'),
    esc_html($props['labelSeconds'] ?? 'Seconds'),
  ];
  $expired = esc_html($props['expiredText'] ?? 'Time is up!');
  $safe_id = esc_attr($id);
  $a = nomentor_element_attrs($id, $props, 'nm-timer-wrap');
  $html_id = $a['html_id'];

  $bw = intval($props['boxWidth'] ?? 20);
  $box_rules = [
    "width: calc({$bw}% - 9px)",
    'max-width: calc(25% - 9px)',
    "border-radius: {$radius}px",
    "background-color: {$bg}",
    "color: {$color}",
  ];
  if ($html_id) nomentor_add_css("#{$html_id} .nm-timer-box", $box_rules);

  // Build outer wrapper style with all shared properties
  $outer_parts = [];
  if (!empty($props['direction'])) $outer_parts[] = 'direction: ' . esc_attr($props['direction']);
  nomentor_apply_border($outer_parts, $props);
  $pad = nomentor_resolve_spacing($props, 'padding');
  $mar = nomentor_resolve_spacing($props, 'margin');
  if ($pad) $outer_parts[] = 'padding: ' . $pad;
  if ($mar) $outer_parts[] = 'margin: ' . $mar;
  $_ic = nomentor_inline_css($props['customCss'] ?? ''); if ($_ic) $outer_parts[] = $_ic;
  if ($outer_parts && $html_id) nomentor_add_css("#{$html_id}", $outer_parts);

  $target_js = $has_target ? "'" . esc_js($target) . "'" : 'null';
  // Inline style (not CSS rule) so the JS can clear it and let the class's display:flex take over.
  $hidden_attr = $has_target ? '' : ' style="display:none"';

  return <<<HTML
<div{$a['id_attr']}{$a['cls_attr']} data-nm-id="{$safe_id}"{$hidden_attr}>
  <div class="nm-timer-box"><span class="nm-tn" data-u="d">00</span><span class="nm-timer-label">{$labels[0]}</span></div>
  <div class="nm-timer-box"><span class="nm-tn" data-u="h">00</span><span class="nm-timer-label">{$labels[1]}</span></div>
  <div class="nm-timer-box"><span class="nm-tn" data-u="m">00</span><span class="nm-timer-label">{$labels[2]}</span></div>
  <div class="nm-timer-box"><span class="nm-tn" data-u="s">00</span><span class="nm-timer-label">{$labels[3]}</span></div>
</div>
<script>
(function(){
  var id='{$safe_id}',el=document.getElementById('{$html_id}')||document.getElementById('nm-timer-'+id);if(!el)return;
  var t=null,iv=null,original=el.innerHTML;
  function tick(){
    var d=t-Date.now();
    if(d<=0){clearInterval(iv);iv=null;el.innerHTML='<div style="text-align:center;font-size:1.5em;font-weight:700;padding:20px;color:{$color}">{$expired}</div>';return;}
    var ns=el.querySelectorAll('.nm-tn');
    ns[0].textContent=String(Math.floor(d/864e5)).padStart(2,'0');
    ns[1].textContent=String(Math.floor(d/36e5%24)).padStart(2,'0');
    ns[2].textContent=String(Math.floor(d/6e4%60)).padStart(2,'0');
    ns[3].textContent=String(Math.floor(d/1e3%60)).padStart(2,'0');
  }
  function setDate(date){
    if(date==null){el.style.display='none';if(iv){clearInterval(iv);iv=null;}t=null;return;}
    var parsed=date instanceof Date?date.getTime():(typeof date==='number'?date:new Date(date).getTime());
    if(isNaN(parsed))return;
    t=parsed;el.innerHTML=original;el.style.display='';
    if(iv)clearInterval(iv);
    tick();iv=setInterval(tick,1000);
  }
  (window.nmTimers=window.nmTimers||{})[id]=setDate;
  window.nmTimerSet=window.nmTimerSet||function(i,d){var f=(window.nmTimers||{})[i];if(f)f(d);};
  var initial={$target_js};
  if(initial!==null)setDate(initial);
})();
</script>

HTML;
}

/**
 * Get validation messages from global/page settings.
 * Returns associative array with keys: required, email, phone, number.
 */
function nomentor_get_validation_messages() {
  $global_raw = get_option('nomentor_global_settings', '{}');
  $gs = json_decode($global_raw, true) ?: [];
  $page_settings_raw = get_post_meta(get_the_ID() ?: 0, '_nomentor_page_settings', true);
  $ps = $page_settings_raw ? json_decode($page_settings_raw, true) : [];
  return [
    'required' => esc_attr($ps['validationMsg_required'] ?? $gs['validationMsg_required'] ?? 'This field is required'),
    'email' => esc_attr($ps['validationMsg_email'] ?? $gs['validationMsg_email'] ?? 'Invalid email address'),
    'phone' => esc_attr($ps['validationMsg_phone'] ?? $gs['validationMsg_phone'] ?? 'Invalid phone number'),
    'number' => esc_attr($ps['validationMsg_number'] ?? $gs['validationMsg_number'] ?? 'Must be a number'),
  ];
}

function nomentor_render_form($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  $fields = $props['fields'] ?? [];
  $safe_id = esc_attr($id);
  $a = nomentor_element_attrs($id, $props, 'nm-form');
  $html_id = $a['html_id'];

  $form_parts = [];
  if (!empty($props['direction'])) $form_parts[] = 'direction: ' . esc_attr($props['direction']);
  if (isset($props['fieldGap']) && $props['fieldGap'] !== '') $form_parts[] = 'gap: ' . intval($props['fieldGap']) . 'px';
  nomentor_apply_border($form_parts, $props);
  $pad = nomentor_resolve_spacing($props, 'padding');
  $mar = nomentor_resolve_spacing($props, 'margin');
  if ($pad) $form_parts[] = 'padding: ' . $pad;
  if ($mar) $form_parts[] = 'margin: ' . $mar;
  $_ic = nomentor_inline_css($props['customCss'] ?? ''); if ($_ic) $form_parts[] = $_ic;
  if ($form_parts && $html_id) nomentor_add_css("#{$html_id}", $form_parts);

  $fields_html = '';
  foreach ($fields as $f) {
    $fields_html .= nomentor_render_form_field($f);
  }

  // Render before/after slot elements
  $before_html = '';
  $after_html = '';
  if (!empty($element['children'])) {
    foreach ($element['children'] as $child) {
      $slot = $child['slot'] ?? '';
      if (!empty($child['elements']) && is_array($child['elements'])) {
        foreach ($child['elements'] as $el) {
          if ($slot === 'before') $before_html .= nomentor_render_element($el);
          else $after_html .= nomentor_render_element($el);
        }
      }
    }
  }

  $validations = [];
  foreach ($fields as $f) {
    $v = ['name' => $f['name'] ?? '', 'required' => !empty($f['required']), 'validation' => $f['validation'] ?? 'none', 'type' => $f['type'] ?? 'text', 'label' => $f['label'] ?? ''];
    if (!empty($f['customValidator'])) $v['customValidator'] = $f['customValidator'];
    $validations[] = $v;
  }
  $validations_attr = esc_attr(json_encode($validations, JSON_UNESCAPED_UNICODE));

  // Validation messages from global/page settings
  $msgs = nomentor_get_validation_messages();
  $msg_required = $msgs['required'];
  $msg_email = $msgs['email'];
  $msg_phone = $msgs['phone'];
  $msg_number = $msgs['number'];

  $validate_script = <<<SCRIPT
<script>
(function(){
var form=document.getElementById('{$html_id}')||document.getElementById('nm-form-{$safe_id}');if(!form)return;
var msgs={required:'{$msg_required}',email:'{$msg_email}',phone:'{$msg_phone}',number:'{$msg_number}'};
var errStyle='border:2px solid #e74c3c;background:rgba(231,76,60,0.05)';
var errTxtStyle='color:#e74c3c;font-size:0.8em;margin-top:4px;padding:4px 8px;background:rgba(231,76,60,0.08);border-radius:4px';
function cErr(el){
  if(!el)return;
  var p=el.parentNode;if(p){var e=p.querySelector('.nm-field-error');if(e)e.remove();}
  el.style.border='';el.style.background='';el.removeAttribute('data-nm-err');
}
function sErr(el,msg){
  cErr(el);
  if(el){el.style.cssText+=';'+errStyle;el.setAttribute('data-nm-err','1');}
  var d=document.createElement('div');d.className='nm-field-error';d.style.cssText=errTxtStyle;
  d.textContent=msg;
  if(el&&el.parentNode)el.parentNode.appendChild(d);
}
async function vField(r){
  var el=form.querySelector('[name="'+r.name+'"]');var val='';
  if(r.type==='radio'){var c=form.querySelector('[name="'+r.name+'"]:checked');val=c?c.value:'';}
  else if(r.type==='checkbox'){val=el&&el.checked?'yes':'';}
  else{val=el?el.value.trim():'';}
  cErr(el);
  if(r.required&&!val){sErr(el,msgs.required);return null;}
  var vt=r.validation&&r.validation!=='none'?r.validation:r.type;
  if(val&&vt==='email'&&!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val)){sErr(el,msgs.email);return null;}
  if(val&&vt==='phone'&&!/^[\d\s\-+().]{7,}$/.test(val)){sErr(el,msgs.phone);return null;}
  if(val&&vt==='number'&&isNaN(val)){sErr(el,msgs.number);return null;}
  if(r.customValidator){
    try{var cv=eval(r.customValidator);if(typeof cv==='function'){var err=await cv(val,r.name);if(err){sErr(el,err);return null;}}}
    catch(e){sErr(el,e.message||'Validation error');return null;}
  }
  return val;
}
var rules=JSON.parse(form.dataset.nmRules||'[]');
form._nmValidate=async function(){
  var msgEl=form.querySelector('.nm-form-message');if(msgEl)msgEl.style.display='none';
  var valid=true,data={};
  for(var i=0;i<rules.length;i++){
    var v=await vField(rules[i]);
    if(v===null)valid=false; else data[rules[i].name]=v;
  }
  return valid?data:null;
};
for(var i=0;i<rules.length;i++){(function(r){
  var els=r.type==='radio'?form.querySelectorAll('[name="'+r.name+'"]'):[form.querySelector('[name="'+r.name+'"]')];
  var evt=r.type==='radio'||r.type==='checkbox'||r.type==='select'?'change':'blur';
  els.forEach(function(el){if(el)el.addEventListener(evt,function(){vField(r);});});
})(rules[i]);}
form.addEventListener('submit',async function(e){e.preventDefault();await form._nmValidate();});
})();
</script>
SCRIPT;

  return <<<HTML
<form{$a['id_attr']}{$a['cls_attr']} data-nm-rules="{$validations_attr}" onsubmit="return false" novalidate>
{$before_html}
{$fields_html}
{$validate_script}
{$after_html}
  <div class="nm-form-message"></div>
</form>

HTML;
}

function nomentor_render_separator($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  $a = nomentor_element_attrs($id, $props, 'nm-separator');
  $html_id = $a['html_id'];

  $color = esc_attr(nomentor_resolve_color($props['lineColor'] ?? '#ddd'));
  $thickness = intval($props['lineThickness'] ?? 1);
  $line_width = esc_attr($props['lineWidth'] ?? '');
  $style = $props['lineStyle'] ?? 'solid';
  $align = $props['lineAlign'] ?? 'center';
  $w = $line_width ?: '100%';
  $align_margin = ['left' => '0 auto 0 0', 'center' => '0 auto', 'right' => '0 0 0 auto'];
  $margin = $align_margin[$align] ?? '0 auto';

  $wrap_parts = ['width: 100%'];
  nomentor_apply_common_style($wrap_parts, $props, $id);

  $hr_parts = ["width: {$w}", "margin: {$margin}"];
  if ($style === 'wave') {
    $h = max($thickness * 2, 6);
    $svg = urlencode("<svg xmlns='http://www.w3.org/2000/svg' width='20' height='6' viewBox='0 0 20 6'><path d='M0 3 Q5 0 10 3 Q15 6 20 3' stroke='{$color}' stroke-width='{$thickness}' fill='none'/></svg>");
    $hr_parts[] = "height: {$h}px";
    $hr_parts[] = "background-image: url(\"data:image/svg+xml,{$svg}\")";
    $hr_parts[] = 'background-repeat: repeat-x';
    $hr_parts[] = 'background-size: 20px 100%';
  } elseif ($style === 'solid') {
    $hr_parts[] = "height: {$thickness}px";
    $hr_parts[] = "background-color: {$color}";
  } else {
    $hr_parts[] = 'height: 0';
    $hr_parts[] = "border-top: {$thickness}px {$style} {$color}";
  }

  if ($html_id) {
    nomentor_add_css("#{$html_id}", $wrap_parts);
    nomentor_add_css("#{$html_id} hr", $hr_parts);
    return "<div{$a['id_attr']}{$a['cls_attr']}><hr></div>\n";
  }

  $wrap_style = implode('; ', $wrap_parts);
  $hr_style = implode('; ', $hr_parts);
  return "<div{$a['cls_attr']} style=\"{$wrap_style}\"><hr style=\"{$hr_style}\"></div>\n";
}

function nomentor_render_form_field($f) {
  $type = $f['type'] ?? 'text';
  $label = esc_html($f['label'] ?? '');
  $name = esc_attr($f['name'] ?? '');
  $placeholder = esc_attr($f['placeholder'] ?? '');
  $required = !empty($f['required']);
  $req_star = $required ? ' <span class="nm-required">*</span>' : '';

  $html = '<div class="nm-field">';
  if ($label && $type !== 'checkbox') $html .= "<label class=\"nm-field-label\">{$label}{$req_star}</label>";

  switch ($type) {
    case 'text': case 'email': case 'phone': case 'number':
      $input_type = $type === 'phone' ? 'tel' : ($type === 'email' ? 'email' : ($type === 'number' ? 'number' : 'text'));
      $html .= "<input type=\"{$input_type}\" name=\"{$name}\" placeholder=\"{$placeholder}\" class=\"nm-field-input\"" . ($required ? ' required' : '') . ">";
      break;
    case 'textarea':
      $html .= "<textarea name=\"{$name}\" placeholder=\"{$placeholder}\" class=\"nm-field-input\" rows=\"3\"" . ($required ? ' required' : '') . "></textarea>";
      break;
    case 'select':
      $html .= "<select name=\"{$name}\" class=\"nm-field-input\"" . ($required ? ' required' : '') . ">";
      $html .= "<option value=\"\">{$placeholder}</option>";
      foreach (($f['options'] ?? []) as $opt) {
        $opt_label = is_array($opt) ? ($opt['label'] ?? '') : $opt;
        $opt_value = is_array($opt) ? ($opt['value'] ?? $opt_label) : $opt;
        $html .= '<option value="' . esc_attr($opt_value) . '">' . esc_html($opt_label) . '</option>';
      }
      $html .= '</select>';
      break;
    case 'radio':
      foreach (($f['options'] ?? []) as $opt) {
        $opt_label = is_array($opt) ? ($opt['label'] ?? '') : $opt;
        $opt_value = is_array($opt) ? ($opt['value'] ?? $opt_label) : $opt;
        $html .= '<label class="nm-field-option"><input type="radio" name="' . $name . '" value="' . esc_attr($opt_value) . '">' . esc_html($opt_label) . '</label>';
      }
      break;
    case 'checkbox':
      $html .= '<label class="nm-field-option"><input type="checkbox" name="' . $name . '">' . $label . $req_star . '</label>';
      break;
  }

  $html .= '</div>';
  return $html;
}

function nomentor_render_list($element) {
  $props = $element['props'] ?? [];
  $id = $element['id'] ?? '';
  $a = nomentor_element_attrs($id, $props, 'nm-list');
  $html_id = $a['html_id'];
  $sel = '#' . $html_id;
  $list_type = ($props['listType'] ?? 'ul') === 'ol' ? 'ol' : 'ul';
  $items = $props['items'] ?? [];
  $default_icon = $props['icon'] ?? '';
  $icon_color = nomentor_resolve_color($props['iconColor'] ?? '');
  $item_bg = nomentor_resolve_color($props['itemBgColor'] ?? '');
  $item_padding = esc_attr($props['itemPadding'] ?? '8px 12px');
  $item_radius = intval($props['itemRadius'] ?? 0);
  $item_gap = intval($props['itemGap'] ?? 4);

  static $default_sizes = [
    'xs' => 0.75, 'sm' => 0.875, 'base' => 1, 'lg' => 1.125,
    'xl' => 1.25, '2xl' => 1.5, '3xl' => 1.875, '4xl' => 2.25,
  ];

  // List container CSS
  $list_rules = ["gap: {$item_gap}px"];
  if ($default_icon) $list_rules[] = 'list-style: none';
  if (!empty($props['fontSize']) && isset($default_sizes[$props['fontSize']])) {
    global $_nomentor_effective_sizes;
    $em = $_nomentor_effective_sizes[$props['fontSize']] ?? $default_sizes[$props['fontSize']];
    $list_rules[] = "font-size: {$em}em";
  }
  if (!empty($props['fontWeight'])) $list_rules[] = 'font-weight: ' . esc_attr($props['fontWeight']);
  if (!empty($props['color'])) $list_rules[] = 'color: ' . esc_attr(nomentor_resolve_color($props['color']));
  if (!empty($props['direction'])) $list_rules[] = 'direction: ' . esc_attr($props['direction']);
  nomentor_apply_border($list_rules, $props);
  $pad = nomentor_resolve_spacing($props, 'padding');
  $mar = nomentor_resolve_spacing($props, 'margin');
  if ($pad) $list_rules[] = 'padding: ' . $pad;
  if ($mar) $list_rules[] = 'margin: ' . $mar;
  $_ic = nomentor_inline_css($props['customCss'] ?? ''); if ($_ic) $list_rules[] = $_ic;
  if ($html_id) nomentor_add_css($sel, $list_rules);

  // Shared item CSS (padding, radius, bg, shadow)
  $item_rules = ["padding: {$item_padding}"];
  if ($item_radius) $item_rules[] = "border-radius: {$item_radius}px";
  if ($item_bg) $item_rules[] = 'background-color: ' . esc_attr($item_bg);
  $item_shadow = nomentor_shadow_to_css($props['itemShadow'] ?? null);
  if ($item_shadow) $item_rules[] = 'box-shadow: ' . $item_shadow;
  if ($html_id) nomentor_add_css("{$sel} .nm-list-item", $item_rules);

  // Icon color
  if ($icon_color && $html_id) {
    nomentor_add_css("{$sel} .nm-list-icon", ['color: ' . esc_attr($icon_color)]);
  }

  $html = "<{$list_type}{$a['id_attr']}{$a['cls_attr']}>\n";
  $icon_weight = floatval($props['iconWeight'] ?? 2);
  foreach ($items as $idx => $item) {
    $text = esc_html($item['text'] ?? '');
    $li_icon = $item['icon'] ?? $default_icon;

    // Per-item overrides go to CSS too
    $li_bg = !empty($item['bgColor']) ? nomentor_resolve_color($item['bgColor']) : '';
    $li_icon_color = !empty($item['iconColor']) ? nomentor_resolve_color($item['iconColor']) : '';
    if (($li_bg || $li_icon_color) && $html_id) {
      $nth = ($idx + 1);
      if ($li_bg) nomentor_add_css("{$sel} .nm-list-item:nth-child({$nth})", ['background-color: ' . esc_attr($li_bg)]);
      if ($li_icon_color) nomentor_add_css("{$sel} .nm-list-item:nth-child({$nth}) .nm-list-icon", ['color: ' . esc_attr($li_icon_color)]);
    }

    $icon_html = '';
    if ($li_icon) {
      $icon_html = '<span class="nm-list-icon">' . nomentor_get_icon_svg($li_icon, '1em', $icon_weight) . '</span>';
    }

    $html .= "  <li class=\"nm-list-item\">{$icon_html}<span>{$text}</span></li>\n";
  }
  $html .= "</{$list_type}>\n";
  return $html;
}

// nomentor_get_icon_svg() is now in includes/lucide-icons.php (auto-generated)
