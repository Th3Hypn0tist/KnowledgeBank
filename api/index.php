<?php
declare(strict_types=1);

// Read-only KnowledgeBank REST API; PHP 7.4+, no dependencies.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache');

function reply(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}
function validId(string $id): bool {
    return preg_match('~\A[a-z0-9][a-z0-9-]{0,127}\z~', $id) === 1;
}
function validPath(string $path): bool {
    if ($path === '' || strlen($path) > 1024 || substr_count($path, '/') >= 20) return false;
    foreach (explode('/', $path) as $id) if (!validId($id)) return false;
    return true;
}
function readNode(string $root, string $path): ?array {
    if (!validPath($path)) return null;
    $dir = $root;
    foreach (explode('/', $path) as $id) {
        $dir .= '/' . $id;
        if (is_link($dir) || !is_dir($dir)) return null;
    }
    $file = $dir . '/index.json';
    if (is_link($file) || !is_file($file) || !is_readable($file)) return null;
    $raw = file_get_contents($file);
    if ($raw === false) throw new RuntimeException('Read failure');
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data) || substr(ltrim($raw), 0, 1) !== '{') throw new RuntimeException('Invalid node');
    return $data;
}
function childIds(array $data): array {
    if (array_key_exists('children', $data)) {
        $ids = $data['children'];
    } elseif (array_key_exists('courses', $data)) {
        if (!is_array($data['courses'])) throw new RuntimeException('Invalid catalogue');
        $ids = [];
        foreach ($data['courses'] as $course) $ids[] = $course['id'] ?? null;
    } else {
        $ids = [];
    }
    if (!is_array($ids)) throw new RuntimeException('Invalid children');
    $seen = [];
    foreach ($ids as $id) {
        if (!is_string($id) || !validId($id) || isset($seen[$id])) throw new RuntimeException('Invalid child');
        $seen[$id] = true;
    }
    return $ids;
}
const PUBLIC_BASE = 'https://aigm.fi/kb';

function sourceUrl(string $path): string {
    return PUBLIC_BASE . '/bank/' . $path . '/index.json';
}
function apiUrl(string $path): string {
    return PUBLIC_BASE . '/api/node/' . $path;
}
function sitemapNode(string $root, string $path, array $data, int &$count): array {
    if (++$count > 10000) throw new RuntimeException('Sitemap limit exceeded');
    $node = ['path'=>$path, 'source'=>sourceUrl($path), 'api'=>apiUrl($path), 'children'=>[]];
    foreach (['title','description','status'] as $key) {
        if (array_key_exists($key, $data)) $node[$key] = $data[$key];
    }
    foreach (childIds($data) as $id) {
        $child = $path . '/' . $id;
        $value = readNode($root, $child);
        if ($value === null) throw new RuntimeException('Missing child');
        $node['children'][] = sitemapNode($root, $child, $value, $count);
    }
    return $node;
}
// Resolve only nodes reachable from a published category catalogue.
function publishedNode(string $root, string $path): ?array {
    if (!validPath($path)) return null;
    $parts = explode('/', $path);
    $current = array_shift($parts);
    $data = readNode($root, $current);
    foreach ($parts as $id) {
        if ($data === null || !in_array($id, childIds($data), true)) return null;
        $current .= '/' . $id;
        $data = readNode($root, $current);
    }
    return $data;
}


function sitemapRoots(string $root, int &$count): array {
    $nodes = [];
    $dirs = scandir($root);
    if ($dirs === false) throw new RuntimeException('Bank unavailable');
    foreach ($dirs as $id) {
        $data = readNode($root, $id);
        if ($data !== null) $nodes[] = sitemapNode($root, $id, $data, $count);
    }
    return $nodes;
}
function flattenNodes(array $nodes): array {
    $flat = [];
    foreach ($nodes as $node) {
        $flat[] = $node;
        foreach (flattenNodes($node['children']) as $child) $flat[] = $child;
    }
    return $flat;
}
function xmlEscape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}
function htmlEscape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function readUrl(string $path, string $lang): string {
    return PUBLIC_BASE . '/read/' . $lang . '/' . $path;
}
function localizedText($value, string $lang, string $fallback = ''): string {
    if (is_array($value)) $value = $value[$lang] ?? '';
    return is_string($value) && trim($value) !== '' ? $value : $fallback;
}
function nodeTitle(array $node, string $path, string $lang): string {
    $fallback = $path === 'courses' ? ($lang === 'fi' ? 'Koulutukset' : 'Courses') : basename($path);
    return localizedText($node['title'] ?? null, $lang, $fallback);
}
function indexableNode(array $node): bool {
    return !isset($node['status']) || $node['status'] === 'complete';
}

function readerLabel(array $node, string $lang): string {
    return ($node['number'] !== '' ? $node['number'].' ' : '').nodeTitle($node, $node['path'], $lang);
}
function readerNumbered(array $node, string $number = ''): array {
    $node['number'] = $number;
    foreach ($node['children'] as $i => $child) {
        $node['children'][$i] = readerNumbered($child, ($number === '' ? '' : $number.'.').($i+1));
    }
    return $node;
}
function readerTree(array $nodes, string $active, string $lang): string {
    $out = '<ol class="kb-tree">';
    foreach ($nodes as $node) {
        $path = $node['path'];
        $selected = $path === $active;
        $expanded = $selected || strpos($active, $path.'/') === 0;
        $label = htmlEscape(readerLabel($node, $lang));
        $link = '<a href="'.htmlEscape(readUrl($path,$lang)).'"'.($selected?' aria-current="page"':'').'>'.$label.'</a>';
        $out .= '<li>';
        if ($node['children']) {
            $out .= '<details'.($expanded?' open':'').'><summary>'.$link.'</summary>'.readerTree($node['children'],$active,$lang).'</details>';
        } else {
            $out .= '<div class="kb-tree-row kb-tree-leaf">'.$link.'</div>';
        }
        $out .= '</li>';
    }
    return $out.'</ol>';
}
function readerImageUrl(string $path, array $image): string {
    $src = $image['src'] ?? '';
    if (!is_string($src) || !preg_match('~\A(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.svg\z~', $src)) throw new RuntimeException('Invalid image');
    return PUBLIC_BASE.'/bank/'.$path.'/'.$src;
}
function readerVisual(string $root, array $group, string $active, string $lang, bool $intro): string {
    $fi = $lang === 'fi';
    $out = '<aside class="kb-course-visual" aria-label="'.($fi?'Pääaiheen kuvat':'Chapter diagrams').'"><details class="kb-ssr-panel" open><summary class="kb-panel-heading">'.htmlEscape($intro?($fi?'Johdannon kuvat':'Introduction diagrams'):readerLabel($group,$lang)).'</summary><div class="kb-visual-list">';
    $count = 0;
    foreach ($intro ? [$group] : flattenNodes([$group]) as $node) {
        $data = readNode($root,$node['path']);
        if ($data === null) throw new RuntimeException('Missing visual node');
        $cards = '';
        foreach ($data['content'][$lang] ?? [] as $i => $block) {
            if (!is_array($block['image'] ?? null)) continue;
            $image = $block['image'];
            $alt = localizedText($image['alt'] ?? null,$lang,localizedText($block['title'] ?? null,$lang));
            $href = ($node['path'] === $active ? '' : readUrl($node['path'],$lang)).'#card-'.($i+1);
            $cards .= '<a class="kb-thumbnail'.($node['path']===$active?' kb-thumb-current-node':'').'" href="'.htmlEscape($href).'" title="'.htmlEscape($alt).'"><img src="'.htmlEscape(readerImageUrl($node['path'],$image)).'" alt="'.htmlEscape($alt).'" loading="lazy" decoding="async"></a>';
            $count++;
        }
        if ($cards !== '') {
            $out .= '<section class="kb-visual-group">';
            if ($node['path'] !== $group['path']) $out .= '<h3>'.htmlEscape(readerLabel($node,$lang)).'</h3>';
            $out .= $cards.'</section>';
        }
    }
    if ($count === 0) $out .= '<p>'.($fi?'Ei kuvia.':'No diagrams.').'</p>';
    return $out.'</div></details></aside>';
}

function renderReadNode(string $root, string $path, string $lang): void {
    if (!validPath($path) || !in_array($lang, ['fi','en'], true)) reply(404, ['error'=>'node_not_found']);
    $data = publishedNode($root, $path);
    if ($data === null) reply(404, ['error'=>'node_not_found']);
    $fi = $lang === 'fi';
    $esc = 'htmlEscape';
    $title = nodeTitle($data, $path, $lang);
    $description = localizedText($data['description'] ?? null, $lang);
    $blocks = $data['content'][$lang] ?? [];
    if (!is_array($blocks)) throw new RuntimeException('Invalid content');
    if ($description === '' && isset($blocks[0]['paragraphs'][0]) && is_string($blocks[0]['paragraphs'][0])) {
        $description = $blocks[0]['paragraphs'][0];
    }
    $parts = explode('/', $path);
    $ancestor = '';
    $crumbs = [];
    $titles = [];
    foreach ($parts as $part) {
        $ancestor = $ancestor === '' ? $part : $ancestor . '/' . $part;
        $item = publishedNode($root, $ancestor);
        if ($item === null) throw new RuntimeException('Missing ancestor');
        $label = nodeTitle($item, $ancestor, $lang);
        $crumbs[] = '<a href="'.$esc(readUrl($ancestor, $lang)).'">'.$esc($label).'</a>';
        $titles[] = $label;
    }
    $courseRoot = null;
    $group = null;
    $ordered = [];
    if ($parts[0] === 'courses' && count($parts) >= 2) {
        $coursePath = implode('/',array_slice($parts,0,2));
        $courseData = publishedNode($root,$coursePath);
        if ($courseData === null) throw new RuntimeException('Missing course');
        $count = 0;
        $courseRoot = readerNumbered(sitemapNode($root,$coursePath,$courseData,$count));
        $ordered = flattenNodes([$courseRoot]);
        $group = $courseRoot;
        if (count($parts) > 2) {
            $groupPath = implode('/',array_slice($parts,0,3));
            foreach ($courseRoot['children'] as $candidate) if ($candidate['path'] === $groupPath) $group = $candidate;
        }
    }
    $pageTitle = implode(' | ', array_reverse($titles)) . ' | AIGM KnowledgeBank';
    $out = '<!doctype html><html lang="'.$lang.'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$esc($pageTitle).'</title>';
    if ($description !== '') $out .= '<meta name="description" content="'.$esc($description).'">';
    $out .= '<link rel="canonical" href="'.$esc(readUrl($path, $lang)).'">';
    foreach (['fi','en'] as $locale) {
        $out .= '<link rel="alternate" hreflang="'.$locale.'" href="'.$esc(readUrl($path, $locale)).'">';
    }
    $out .= '<link rel="alternate" type="application/json" href="'.$esc(apiUrl($path)).'">';
    if (!indexableNode($data)) $out .= '<meta name="robots" content="noindex,follow">';
    $out .= '<link rel="stylesheet" href="/site.css"><link rel="stylesheet" href="/kb/style/bank.css?v=12"></head><body'.($courseRoot?' class="kb-reader-active"':'').'><div class="topline"></div><div class="shell'.($courseRoot?' kb-reader-shell':'').'">';
    $out .= '<header class="site-header"><a class="identity" href="'.$esc(readUrl('courses',$lang)).'"><span class="identity-copy"><span class="identity-name">AIGM</span><span class="identity-section">KnowledgeBank</span></span></a><div class="header-actions"><div class="languages">';
    foreach (['fi','en'] as $locale) {
        $out .= '<a hreflang="'.$locale.'" href="'.$esc(readUrl($path, $locale)).'"'.($locale === $lang ? ' aria-current="page"' : '').'>'.strtoupper($locale).'</a>';
    }
    $out .= '</div></div></header><main class="kb-page">';
    if ($courseRoot) {
        $out .= '<div class="kb-reader"><div class="kb-reader-bar"><a class="kb-reader-title" href="'.$esc(readUrl($courseRoot['path'],$lang)).'">'.$esc(nodeTitle($courseRoot,$courseRoot['path'],$lang)).'</a>';
    }
    $out .= '<nav class="kb-breadcrumb" aria-label="'.($fi?'Sijainti':'Location').'">'.implode(' / ', $crumbs).'</nav>';
    if ($courseRoot) {
        $out .= '</div><div class="kb-course-layout"><nav class="kb-course-nav" aria-label="'.($fi?'Kurssin sisältö':'Course contents').'"><details class="kb-ssr-panel" open><summary class="kb-panel-heading">'.($fi?'Kurssin sisältö':'Course contents').'</summary>';
        $out .= '<a class="kb-intro-link" href="'.$esc(readUrl($courseRoot['path'],$lang)).'"'.($path===$courseRoot['path']?' aria-current="page"':'').'>'.($fi?'Johdanto':'Introduction').'</a>';
        $out .= readerTree($courseRoot['children'],$path,$lang).'</details></nav><div class="kb-course-content">';
    }
    $out .= '<article class="kb-node kb-selected-node"><h1>'.$esc($title).'</h1>';
    $summary = localizedText($data['description'] ?? null, $lang);
    if ($summary !== '') $out .= '<p class="lead">'.$esc($summary).'</p>';
    if (!indexableNode($data)) $out .= '<p>'.($fi?'Sisältö on keskeneräinen.':'Content is incomplete.').'</p>';
    foreach ($blocks as $i => $block) {
        $out .= '<section class="kb-ssr-card" id="card-'.($i+1).'"><h2>'.$esc(localizedText($block['title'] ?? null, $lang)).'</h2>';
        $image = $block['image'] ?? null;
        if (is_array($image)) {
            $imgUrl = readerImageUrl($path,$image);
            $out .= '<img src="'.$esc($imgUrl).'" alt="'.$esc(localizedText($image['alt'] ?? null, $lang)).'" loading="lazy" decoding="async" style="display:block;width:100%;height:auto">';
        }
        foreach ($block['paragraphs'] ?? [] as $paragraph) {
            if (!is_string($paragraph)) throw new RuntimeException('Invalid paragraph');
            $out .= '<p>'.$esc($paragraph).'</p>';
        }
        $out .= '</section>';
    }
    $children = childIds($data);
    if ($children) {
        $out .= '<nav aria-label="'.($fi?'Aliaiheet':'Subtopics').'"><h2>'.($fi?'Aliaiheet':'Subtopics').'</h2><ul>';
        foreach ($children as $id) {
            $childPath = $path . '/' . $id;
            $child = readNode($root, $childPath);
            if ($child === null) throw new RuntimeException('Missing child');
            $out .= '<li><a href="'.$esc(readUrl($childPath, $lang)).'">'.$esc(nodeTitle($child, $childPath, $lang)).'</a>';
            $childDescription = localizedText($child['description'] ?? null, $lang);
            if ($childDescription !== '') $out .= '<p>'.$esc($childDescription).'</p>';
            $out .= '</li>';
        }
        $out .= '</ul></nav>';
    }
    if ($courseRoot) {
        foreach ($ordered as $i => $node) {
            if ($node['path'] !== $path) continue;
            $out .= '<nav class="kb-reader-pager" aria-label="'.($fi?'Edellinen ja seuraava aihe':'Previous and next topic').'">';
            $prev = $ordered[$i-1] ?? null;
            $next = $ordered[$i+1] ?? null;
            $out .= $prev ? '<a href="'.$esc(readUrl($prev['path'],$lang)).'">← '.$esc(readerLabel($prev,$lang)).'</a>' : '<span></span>';
            $out .= $next ? '<a href="'.$esc(readUrl($next['path'],$lang)).'">'.$esc(readerLabel($next,$lang)).' →</a>' : '<span></span>';
            $out .= '</nav>';
            break;
        }
    }
    $out .= '</article><p><a href="'.$esc(apiUrl($path)).'">JSON API</a> · <a href="'.PUBLIC_BASE.'/sitemap.html">'.($fi?'Sisältöhakemisto':'Content index').'</a></p>';
    if ($courseRoot) {
        $out .= '</div>'.readerVisual($root,$group,$path,$lang,$group['path']===$courseRoot['path']).'</div></div>';
    }
    $out .= '</main><footer class="bottom"><a href="'.$esc(readUrl('courses',$lang)).'">KnowledgeBank</a><a href="'.PUBLIC_BASE.'/llms.txt">llms.txt</a><a href="'.PUBLIC_BASE.'/sitemap.xml">XML sitemap</a></footer></div></body></html>';
    header('Content-Type: text/html; charset=utf-8');
    echo $out;
    exit;
}

function crawlerSitemap(string $root, bool $html): void {
    $count = 0;
    $nodes = flattenNodes(sitemapRoots($root, $count));
    if ($html) {
        $out = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>AIGM KnowledgeBank — Content index</title><link rel="stylesheet" href="/site.css"></head><body><main class="shell"><h1>AIGM KnowledgeBank — Content index</h1><p>Live link directory generated from the authoritative bank JSON hierarchy. Read a topic as HTML in Finnish or English, or retrieve its JSON via the REST API. Outline entries are not finished lessons.</p><p><a href="'.PUBLIC_BASE.'/">KnowledgeBank</a> · <a href="'.PUBLIC_BASE.'/llms.txt">LLM instructions</a> · <a href="'.PUBLIC_BASE.'/api/sitemap">JSON sitemap</a> · <a href="'.PUBLIC_BASE.'/sitemap.xml">XML sitemap</a></p><ul>';
        foreach ($nodes as $node) {
            $out .= '<li><a href="'.htmlEscape(readUrl($node['path'], 'fi')).'">'.htmlEscape(nodeTitle($node, $node['path'], 'fi')).' (FI)</a> · <a href="'.htmlEscape(readUrl($node['path'], 'en')).'">'.htmlEscape(nodeTitle($node, $node['path'], 'en')).' (EN)</a> · <a href="'.htmlEscape($node['api']).'">JSON</a> ['.htmlEscape((string)($node['status'] ?? 'catalogue')).']</li>';
        }
        $out .= '</ul></main></body></html>';
        header('Content-Type: text/html; charset=utf-8');
        echo $out;
        exit;
    }
    $urls = [PUBLIC_BASE.'/sitemap.html'];
    foreach ($nodes as $node) {
        if (indexableNode($node)) {
            foreach (['fi','en'] as $lang) $urls[] = readUrl($node['path'], $lang);
        }
    }
    $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
    foreach (array_unique($urls) as $url) $out .= '  <url><loc>'.xmlEscape($url).'</loc></url>'."\n";
    $out .= '</urlset>'."\n";
    header('Content-Type: application/xml; charset=utf-8');
    echo $out;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    reply(405, ['error'=>'method_not_allowed']);
}
try {
    $root = realpath(__DIR__ . '/../bank');
    if ($root === false || !is_dir($root)) throw new RuntimeException('Bank unavailable');
    $requestUri = $_SERVER['REQUEST_URI'] ?? '';
    $requestPath = parse_url($requestUri, PHP_URL_PATH);
    if (in_array($requestPath, ['/kb','/kb/','/kb/index.php','/kb/index.html'], true)) {
        $query = [];
        parse_str((string)parse_url($requestUri, PHP_URL_QUERY), $query);
        $lang = ($query['lang'] ?? '') === 'en' ? 'en' : 'fi';
        $path = 'courses';
        if (array_key_exists('course',$query)) {
            $id = $query['course'];
            if (!is_string($id) || !validId($id) || publishedNode($root,'courses/'.$id) === null) reply(404,['error'=>'node_not_found']);
            $path .= '/'.$id;
        }
        header('Location: '.readUrl($path,$lang),true,301);
        exit;
    }
    if ($requestPath === '/kb/sitemap.xml' || $requestPath === '/kb/sitemap.html') {
        crawlerSitemap($root, $requestPath === '/kb/sitemap.html');
    }
    if (is_string($requestPath) && strpos($requestPath, '/kb/read/') === 0) {
        $readRoute = substr($requestPath, strlen('/kb/read/'));
        $readParts = explode('/', $readRoute, 2);
        renderReadNode($root, $readParts[1] ?? '', $readParts[0]);
    }
    // PATH_INFO supports direct index.php routes; Apache rewrite supports clean URLs.
    $route = $_SERVER['PATH_INFO'] ?? '';
    if ($route === '') {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if (is_string($uri) && strpos($uri, '/kb/api/') === 0) {
            $route = substr($uri, strlen('/kb/api/'));
            if ($route === 'index.php') $route = '';
            elseif (strpos($route, 'index.php/') === 0) $route = substr($route, 10);
        }
    }
    $route = trim($route, '/');
    // XML representation of the existing crawler sitemap; no separate content index.
    if ($route === 'sitemap/xml') {
        crawlerSitemap($root, false);
    }
    if ($route === '') {
        reply(200, ['version'=>1, 'sitemap'=>PUBLIC_BASE . '/api/sitemap', 'node'=>PUBLIC_BASE . '/api/node/{path}', 'sitemap_xml'=>PUBLIC_BASE . '/api/sitemap/xml', 'crawler_sitemap_xml'=>PUBLIC_BASE . '/sitemap.xml', 'sitemap_html'=>PUBLIC_BASE . '/sitemap.html', 'read'=>PUBLIC_BASE . '/read/{lang}/{path}', 'llms'=>PUBLIC_BASE . '/llms.txt']);
    }
    $parts = explode('/', $route, 2);
    $kind = $parts[0];
    $path = $parts[1] ?? '';
    if (!in_array($kind, ['sitemap','node'], true)) reply(404, ['error'=>'route_not_found']);
    if ($path !== '' && !validPath($path)) reply(400, ['error'=>'invalid_path']);
    if ($kind === 'node') {
        if ($path === '') reply(400, ['error'=>'path_required']);
        $data = publishedNode($root, $path);
        if ($data === null) reply(404, ['error'=>'node_not_found']);
        reply(200, ['path'=>$path,'source'=>sourceUrl($path),'data'=>$data]);
    }
    $count = 0;
    $nodes = [];
    if ($path !== '') {
        $data = publishedNode($root, $path);
        if ($data === null) reply(404, ['error'=>'node_not_found']);
        $nodes[] = sitemapNode($root, $path, $data, $count);
    } else {
        $nodes = sitemapRoots($root, $count);
    }
    reply(200, ['version'=>1,'root'=>PUBLIC_BASE . '/bank/','count'=>$count,'nodes'=>$nodes]);
} catch (Throwable $e) {
    error_log('KnowledgeBank API: ' . $e->getMessage());
    reply(500, ['error'=>'content_unavailable']);
}
