<?php
declare(strict_types=1);

require_once __DIR__ . '/MetadataResolver.php';
require_once __DIR__ . '/BrainGraph.php';
require_once __DIR__ . '/WebsiteWorkspace.php';
require_once __DIR__ . '/FactoryPages.php';

final class BrainRepository
{
    private string $sourceRoot;
    private string $projectRoot;
    private array $thoughts = [];
    private array $links = [];
    private array $pages = [];
    private array $attachments = [];
    private ?array $graph = null;
    private MetadataResolver $metadata;
    private bool $canonicalGraphMode = false;

    public function __construct(string $projectRoot, array $site = [])
    {
        $this->metadata = new MetadataResolver($site);
        $root = rtrim($projectRoot, DIRECTORY_SEPARATOR);
        $this->projectRoot = $root;
        $this->sourceRoot = $root . '/brain/raw';

        // RP 0.9: root-level graph.json is the canonical publication source.
        // If it exists, it always wins over any older TheBrain snapshot that may
        // still be present below brain/raw or brain/graph. Those folders remain
        // source/import material only and must never silently override graph.json.
        $canonical = $root . '/graph.json';
        if (is_file($canonical)) {
            $this->loadCanonicalGraph($canonical);
            $this->resolveEntityModels();
            return;
        }

        // Legacy/TheBrain fallback for projects that do not yet have a canonical
        // root graph.json.
        $this->graph = BrainGraph::load($root . '/brain/graph/graph.json');
        if (!is_file($this->sourceRoot . '/thoughts.json')) {
            throw new RuntimeException('No approved Brain snapshot or canonical graph.json found.');
        }
        foreach ($this->readNdjson($this->sourceRoot . '/thoughts.json') as $thought) {
            if (isset($thought['Id'])) $this->thoughts[$thought['Id']] = $thought;
        }
        $this->links = $this->readNdjson($this->sourceRoot . '/links.json');
        if (is_file($this->sourceRoot . '/attachments.json')) $this->attachments = $this->readNdjson($this->sourceRoot . '/attachments.json');
        $this->loadPages();
        $this->resolveEntityModels();
    }

    public function allPages(): array
    {
        return array_values($this->pages);
    }


    /**
     * Read authored page content from a migrated site's existing HTML page.
     *
     * This is intentionally READ-ONLY. It never creates, rewrites or repairs
     * files below the migrated source root. Generated Discover/reflection
     * blocks are removed because Publisher adds those separately.
     */
    public function migratedAuthoredHtml(array $page): ?string
    {
        // Existing migrated WOW pages are authoritative for authored HTML.
        // This method is strictly READ-ONLY: it never creates, changes or
        // removes anything below sourceRoot.
        $manifestFile = $this->projectRoot . '/MIGRATION-MANIFEST.json';
        if (!is_file($manifestFile)) return null;
        try {
            $manifest = json_decode((string)file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        $root = rtrim(str_replace('\\', '/', trim((string)($manifest['sourceRoot'] ?? ''))), '/');
        if ($root === '' || !is_dir($root)) return null;

        $url = trim((string)($page['url'] ?? ''));
        if ($url === '' || $url === '/') return null;
        $path = trim((string)(parse_url($url, PHP_URL_PATH) ?? $url), '/');
        if ($path === '') return null;
        $file = $root . '/' . $path . '/index.html';

        // A genuinely new page may not have a source file yet. In that case
        // GraphSource may use canonical graph content. Existing files, however,
        // must never silently degrade to empty/placeholder content.
        if (!is_file($file)) return null;
        $html = (string)file_get_contents($file);
        if ($html === '') {
            throw new RuntimeException('Migrated WOW source page is empty: ' . $file);
        }

        // Proven WOW contract (verified against existing Introduction and Essay
        // pages): authored HTML starts immediately inside .page-content and ends
        // before generated Discover / Reader Reflections content.
        if (!preg_match('~<div\b[^>]*class=["\'][^"\']*\bpage-content\b[^"\']*["\'][^>]*data-reading-content[^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException('Cannot find authored-content start in migrated WOW page: ' . $file);
        }
        $start = $m[0][1] + strlen($m[0][0]);

        $tail = substr($html, $start);
        $endOffsets = [];
        foreach ([
            '~<aside\b[^>]*class=["\'][^"\']*\bwow-discover\b~i',
            '~<section\b[^>]*class=["\'][^"\']*\breader-reflections\b~i',
            '~</div>\s*</article>\s*</main>~i',
        ] as $pattern) {
            if (preg_match($pattern, $tail, $endMatch, PREG_OFFSET_CAPTURE)) {
                $endOffsets[] = $endMatch[0][1];
            }
        }
        if ($endOffsets === []) {
            throw new RuntimeException('Cannot find authored-content end in migrated WOW page: ' . $file);
        }

        $out = trim(substr($tail, 0, min($endOffsets)));
        if ($out === '') {
            throw new RuntimeException('Authored content extracted as empty from migrated WOW page: ' . $file);
        }
        return $out;
    }

    public function mediaPagePath(array $page): string
    {
        $url = trim((string)($page['url'] ?? ''), '/');
        if ($url === '') return 'home';
        $segments = array_values(array_filter(explode('/', $url), static fn(string $v): bool => $v !== ''));
        $segments = array_map(fn(string $v): string => $this->slugify(rawurldecode($v)), $segments);
        return implode('/', $segments) ?: 'home';
    }

    public function pageByUrl(string $url): ?array
    {
        $url = $this->normaliseUrl($url);
        foreach ($this->pages as $page) if ($this->normaliseUrl((string)$page['url']) === $url && $page['published']) return $page;
        return null;
    }

    public function pageById(string $id): ?array
    {
        $page = $this->pages[$id] ?? null;
        return ($page && $page['published']) ? $page : null;
    }

    /**
     * Resolve an old internal URL declared with `redirect-from:` to the
     * canonical URL of a currently published page.
     *
     * The first implementation deliberately supports one scalar URL per page.
     * Invalid/external values, self-redirects and collisions with live pages
     * are ignored safely.
     */
    public function redirectTargetForUrl(string $url): ?string
    {
        $source = $this->normaliseUrl($url);

        // A live published page always wins over redirect metadata.
        if ($this->pageByUrl($source) !== null) return null;

        foreach ($this->pages as $page) {
            if (empty($page['published'])) continue;

            $raw = trim((string)($page['explicit_meta']['redirect-from'] ?? ''));
            if ($raw === '') continue;

            // redirect-from is for internal site paths only.
            if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $raw) || str_starts_with($raw, '//')) continue;

            $from = $this->normaliseUrl($raw);
            $target = $this->normaliseUrl((string)$page['url']);

            if ($from === $target) continue;
            if ($from === $source) return $target;
        }

        return null;
    }

    public function sitemapPages(): array
    {
        $items = [];
        foreach ($this->pages as $page) {
            if (empty($page['published'])) continue;
            $lastmod = trim((string)($page['updated'] ?? ''));
            if ($lastmod === '') $lastmod = trim((string)($page['published_date'] ?? ''));
            $page['sitemap_lastmod'] = $lastmod;
            $items[] = $page;
        }
        usort($items, static fn(array $a,array $b): int => strcmp((string)($a['url'] ?? ''),(string)($b['url'] ?? '')));
        return $items;
    }

    public function feedPages(): array
    {
        $items = [];
        foreach ($this->pages as $page) {
            if (empty($page['published'])) continue;
            $feed = strtolower(trim((string)($page['explicit_meta']['feed'] ?? '')));
            if (!in_array($feed, ['yes','true','1','on'], true)) continue;
            // feed-date is optional: never silently discard an opted-in page.
            $date = '';
            foreach ([$page['explicit_meta']['feed-date'] ?? '', $page['published_date'] ?? '', $page['updated'] ?? ''] as $candidate) {
                $candidate = trim((string)$candidate);
                if ($candidate !== '' && strtotime($candidate) !== false) { $date = $candidate; break; }
            }
            $page['feed_date'] = $date;
            $items[] = $page;
        }
        usort($items, static fn(array $a,array $b): int =>
            ((strtotime((string)($b['feed_date'] ?? '')) ?: 0) <=> (strtotime((string)($a['feed_date'] ?? '')) ?: 0))
            ?: strcmp((string)($a['url'] ?? ''), (string)($b['url'] ?? ''))
        );
        return $items;
    }

    /**
     * RP publication policy.
     *
     * Publication state is source-neutral. Every source adapter may supply
     * status metadata, but this repository is the single authority that turns
     * it into public/not-public state.
     *
     * Editorial states draft/private/unpublished always win over any positive
     * published flag. With no editorial exclusion, the source's normal
     * publishability decision is preserved.
     */
    private function publicationAllowed(array $explicitMeta, bool $sourcePublished, ?string $thoughtId = null): bool
    {
        $status = strtolower(trim((string)($explicitMeta['status'] ?? '')));
        if ($status === '' && $thoughtId !== null) {
            $status = strtolower(trim((string)($this->thoughts[$thoughtId]['Status'] ?? '')));
        }

        if (in_array($status, ['draft', 'private', 'unpublished'], true)) return false;
        return $sourcePublished;
    }

    /**
     * BWP navigation visibility policy.
     * A published page with `navigation: no` remains directly reachable,
     * indexable and usable as a redirect/thank-you target, but is omitted
     * from generated navigation relationships.
     */
    private function navigationVisible(?array $page): bool
    {
        if(!$page || empty($page['published'])) return false;
        $raw=strtolower(trim((string)($page['explicit_meta']['navigation'] ?? 'yes')));
        return !in_array($raw,['no','false','0','off','hidden'],true);
    }

    /**
     * Editorially excluded pages are not structural Thoughts. A draft/private
     * page is authoring state and must not leak into any public navigation.
     * Structural Thoughts are represented by pages without an editorial status.
     */
    private function editoriallyExcluded(?array $page, ?string $thoughtId = null): bool
    {
        $status = strtolower(trim((string)($page['explicit_meta']['status'] ?? '')));
        if ($status === '' && $thoughtId !== null) {
            $status = strtolower(trim((string)($this->thoughts[$thoughtId]['Status'] ?? '')));
        }
        return !$this->publicationAllowed(['status' => $status], true, $thoughtId);
    }

    public function navigation(): array
    {
        $rootId = $this->rootThoughtId();
        if (!$rootId) return [];
        $items = [];
        foreach ($this->childrenOf($rootId) as $id) {
            if (isset($this->pages[$id]) && $this->navigationVisible($this->pages[$id])) $items[] = $this->pages[$id];
        }
        return $this->sortPages($items);
    }

    /**
     * Return the published Brain root/home page as a navigation node.
     *
     * navigationTree() intentionally starts with the root's children. Themes
     * that want an explicit Home/Introduction entry can use this node without
     * nesting all top-level navigation underneath it.
     */
    public function navigationHomeNode(): ?array
    {
        foreach ($this->pages as $id => $page) {
            if (empty($page['published']) || !$this->navigationVisible($page)) continue;
            if (empty($page['meta']['home'])) continue;

            return [
                'id' => (string)$id,
                'title' => (string)($page['title'] ?? $this->thoughts[$id]['Name'] ?? 'Home'),
                'url' => (string)($page['url'] ?? '/'),
                'published' => true,
                'structural' => false,
                'children' => [],
                'home' => true,
            ];
        }

        return null;
    }

    /**
     * Full hierarchical site navigation for themes that render a tree/drawer.
     *
     * Published Thoughts become links. Structural/unpublished Thoughts are kept
     * as labels when they contain visible descendants. A page with
     * `navigation: no` is omitted while its visible descendants are promoted,
     * so hiding a container never makes an entire branch unreachable.
     */
    public function navigationBranch(string $id): array
    {
        return $this->navigationTreeChildren($id, 0, 12, []);
    }

    public function navigationTree(int $maxDepth = 12): array
    {
        $rootId = $this->rootThoughtId();
        if (!$rootId || $maxDepth < 1) return [];

        $nodes = $this->navigationTreeChildren($rootId, 0, $maxDepth, []);
        $home = $this->navigationHomeNode();

        if ($home) {
            $homeId = (string)$home['id'];
            $promoted = [];

            foreach ($nodes as $node) {
                if ((string)($node['id'] ?? '') !== $homeId) {
                    $promoted[] = $node;
                    continue;
                }

                foreach (($node['children'] ?? []) as $child) {
                    $promoted[] = $child;
                }
            }

            $nodes = $promoted;
        }

        // RP v0.9o — content-only TheBrain reachability projection.
        //
        // Selecting a sensible homepage can move the public site root away from
        // TheBrain's original/root structure. A published page can then still
        // have parents in the source graph while being unreachable from the
        // public navigation tree. That is not a true orphan.
        //
        // For ordinary/content-only Brains, preserve two deliberate signals:
        //   1. a genuinely parentless published page;
        //   2. a published page connected directly to the selected homepage by
        //      a TheBrain Jump relation.
        //
        // Only pages not already reachable are promoted to top level.
        if ($this->isContentOnlyTheBrainGraph()) {
            $represented = [];
            $collect = static function (array $items) use (&$collect, &$represented): void {
                foreach ($items as $item) {
                    $id = (string)($item['id'] ?? '');
                    if ($id !== '') $represented[$id] = true;
                    $children = $item['children'] ?? [];
                    if (is_array($children) && $children) $collect($children);
                }
            };
            $collect($nodes);

            $homeId = $home ? (string)($home['id'] ?? '') : (string)$rootId;
            $homeJumpIds = $homeId !== '' ? array_fill_keys($this->jumpIdsOf($homeId), true) : [];

            foreach ($this->pages as $id => $page) {
                $id = (string)$id;
                if ($id === '' || $id === $homeId || isset($represented[$id])) continue;
                if (!$this->navigationVisible($page)) continue;

                $parents = $this->parentIdsOf($id);
                $isTrueOrphan = count($parents) === 0;
                $isDirectHomeJump = isset($homeJumpIds[$id]);

                if (!$isTrueOrphan && !$isDirectHomeJump) continue;

                $nodes[] = [
                    'id' => $id,
                    'title' => (string)($page['title'] ?? $this->thoughts[$id]['Name'] ?? ''),
                    'url' => (string)($page['url'] ?? ''),
                    'published' => true,
                    'structural' => false,
                    'children' => [],
                    'promoted' => $isDirectHomeJump ? 'home-jump' : 'orphan',
                ];
                $represented[$id] = true;
            }

            usort($nodes, function (array $a, array $b): int {
                $ap = $this->pages[$a['id']] ?? null;
                $bp = $this->pages[$b['id']] ?? null;
                $ao = $ap['meta']['order'] ?? null;
                $bo = $bp['meta']['order'] ?? null;
                if ($ao !== null && $bo !== null && (float)$ao !== (float)$bo) return (float)$ao <=> (float)$bo;
                if ($ao !== null && $bo === null) return -1;
                if ($ao === null && $bo !== null) return 1;
                // No explicit order: preserve canonical/source order.
                return 0;
            });
        }

        return $nodes;
    }
    private function navigationTreeChildren(string $parentId, int $depth, int $maxDepth, array $seen): array
    {
        if ($depth >= $maxDepth || isset($seen[$parentId])) return [];
        $seen[$parentId] = true;

        $nodes = [];
        foreach ($this->childrenOf($parentId) as $id) {
            if (isset($seen[$id]) || !isset($this->thoughts[$id])) continue;

            $page = $this->pages[$id] ?? null;

            // Draft/private/unpublished is editorial state, not site structure.
            // Hide the complete branch rather than promoting descendants.
            if ($this->editoriallyExcluded($page, $id)) continue;

            $children = $this->navigationTreeChildren($id, $depth + 1, $maxDepth, $seen);

            // A non-page Thought (including explicit `page: no`) is structural
            // graph data, not a public menu entry. TheBrain system/organizational
            // Thoughts (Kind != 1) are transparent for the same reason. Promote
            // their visible descendants instead of exposing the container.
            if (!$page || !$this->publicStructuralContainer($id)) {
                foreach ($children as $child) $nodes[] = $child;
                continue;
            }

            // navigation:no hides only this page, not its descendants.
            if (!empty($page['published']) && !$this->navigationVisible($page)) {
                foreach ($children as $child) $nodes[] = $child;
                continue;
            }

            $published = (bool)($page['published'] ?? false);
            if (!$published && !$children) continue;

            $nodes[] = [
                'id' => $id,
                'title' => $page['title'] ?? (string)($this->thoughts[$id]['Name'] ?? ''),
                'url' => $published ? (string)$page['url'] : null,
                'published' => $published,
                'structural' => !$published,
                'children' => $children,
            ];
        }

        usort($nodes, function (array $a, array $b): int {
            $ap = $this->pages[$a['id']] ?? null;
            $bp = $this->pages[$b['id']] ?? null;
            $ao = $ap['meta']['order'] ?? null;
            $bo = $bp['meta']['order'] ?? null;
            if ($ao !== null && $bo !== null && (float)$ao !== (float)$bo) return (float)$ao <=> (float)$bo;
            if ($ao !== null && $bo === null) return -1;
            if ($ao === null && $bo !== null) return 1;
            // No explicit order: preserve canonical/source order.
            return 0;
        });

        return $nodes;
    }

    public function childrenForPage(array $page): array
    {
        $items = [];
        foreach ($this->childrenOf($page['id']) as $id) {
            if (isset($this->pages[$id]) && $this->navigationVisible($this->pages[$id])) $items[] = $this->pages[$id];
        }
        return $this->sortPages($items);
    }

    public function brainNavigationForPage(array $page): array
    {
        $id = (string)($page['id'] ?? '');
        // Public "Part Of" follows through transparent structural Thoughts.
        // A direct page:no/non-published parent organizes the Brain, but should
        // not itself become a public Rhizome label. Resolve upward until the
        // first published/navigation-visible ancestor(s) are reached.
        $parentIds=$this->publicParentIdsOf($id);
        $childIds=$this->childrenOf($id);
        $jumpIds=$this->jumpIdsOf($id);
        // Siblings in canonical graphs are inferred from shared parents. An
        // explicit parent/child/jump relation is more informative and wins in
        // the public projection, so the same Thought is never shown twice.
        $claimed=array_fill_keys(array_merge($parentIds,$childIds,$jumpIds),true);
        $siblingIds=array_values(array_filter($this->explicitSiblingIdsOf($id),static fn(string $x):bool=>!isset($claimed[$x])));
        $childSort='';
        $sp=is_array($page['structured_page']??null)?$page['structured_page']:[];
        $query=is_array($sp['query']??null)?$sp['query']:[];
        if(strtolower(trim((string)($sp['kind']??'')))==='collection') {
            $childSort=trim((string)($query['sort']??''));
        }
        return [
            'parents' => $this->relationItems($parentIds, '', true),
            'children' => $this->relationItems($childIds,$childSort),
            'siblings' => $this->relationItems($siblingIds),
            'jumps' => $this->relationItems($jumpIds),
        ];
    }

    /**
     * Return the primary hierarchical path to a page.
     * The site root is omitted because the site brand/home link already provides it.
     * Structural Thoughts remain in the path with url=null.
     */
    public function breadcrumbPathForPage(array $page): array
    {
        $id = (string)($page['id'] ?? '');
        if ($id === '' || !isset($this->thoughts[$id])) return [];

        // RP v0.9p1: in content-only TheBrain projects, breadcrumbs follow
        // the same path that RP exposes in its public navigation tree.
        if ($this->isContentOnlyTheBrainGraph()) {
            $path = $this->publicNavigationPathTo($id, $this->navigationTree());
            if ($path !== null) {
                $crumbs = [];
                $last = count($path) - 1;

                foreach ($path as $index => $node) {
                    $nodeId = (string)($node['id'] ?? '');
                    if ($nodeId === '') continue;

                    $isCurrent = $index === $last;
                    $published = !empty($node['published']);
                    $url = $node['url'] ?? null;

                    $crumbs[] = [
                        'id' => $nodeId,
                        'title' => (string)($node['title'] ?? $this->thoughts[$nodeId]['Name'] ?? ''),
                        'url' => (!$isCurrent && $published && is_string($url) && $url !== '') ? $url : null,
                        'published' => $published,
                        'current' => $isCurrent,
                        'structural' => !empty($node['structural']),
                    ];
                }
                return $crumbs;
            }
        }

        // Existing behaviour remains the fallback.
        $rootId = $this->rootThoughtId();
        $chain = [];
        $current = $id;
        $seen = [];
        $guard = 0;

        while ($current !== '' && $guard++ < 100 && !isset($seen[$current])) {
            $seen[$current] = true;

            if ($current !== $rootId && isset($this->thoughts[$current])) {
                $thought = $this->thoughts[$current];
                $pathPage = $this->pages[$current] ?? null;
                $isCurrent = $current === $id;

                if ($isCurrent || $this->publicStructuralContainer($current)) {
                    $chain[] = [
                        'id' => $current,
                        'title' => $pathPage['title'] ?? (string)($thought['Name'] ?? ''),
                        'url' => (!$isCurrent && $pathPage && $pathPage['published']) ? (string)$pathPage['url'] : null,
                        'published' => (bool)($pathPage['published'] ?? false),
                        'current' => $isCurrent,
                        'structural' => !$pathPage || !(bool)($pathPage['published'] ?? false),
                    ];
                }
            }

            if ($current === $rootId) break;
            $parent = $this->parentOf($current);
            if ($parent === null) break;
            $current = $parent;
        }

        return array_reverse($chain);
    }

    private function publicNavigationPathTo(string $targetId, array $nodes, array $prefix = []): ?array
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) continue;

            $path = $prefix;
            $path[] = $node;

            if ((string)($node['id'] ?? '') === $targetId) return $path;

            $children = $node['children'] ?? [];
            if (is_array($children) && $children) {
                $found = $this->publicNavigationPathTo($targetId, $children, $path);
                if ($found !== null) return $found;
            }
        }

        return null;
    }

    /**
     * BWP BBB Phase 5a — entity + localized-version model.
     *
     * A central entity (currently e.g. type: course) owns shared relationships
     * such as categories/campaigns. A localized page (type: course-version)
     * references the entity by stable id using `course:` and gets its locale
     * from a Jump to a `type: language` Thought.
     */
    public function entityModelForPage(array $page): array
    {
        return is_array($page['entity_model'] ?? null) ? $page['entity_model'] : [];
    }

    /**
     * Development/reporting view of resolved localized content. This is data,
     * not presentation, so themes can decide how to expose it later.
     */
    /**
     * BBB 0.4b — discover published localized courses for a category.
     *
     * Categories remain linked to the non-published central course entity.
     * This resolver follows:
     * category -> course entity -> published course-version
     * and selects the requested/default language without requiring duplicate
     * category links in TheBrain.
     */
    public function coursesForCategoryPage(array $categoryPage, ?string $languageCode = null): array
    {
        if (strtolower(trim((string)($categoryPage['type'] ?? ''))) !== 'category') return [];

        $categoryThoughtId = (string)($categoryPage['id'] ?? '');
        if ($categoryThoughtId === '') return [];

        $wanted = strtolower(trim((string)$languageCode));
        if ($wanted === '') $wanted = $this->defaultLanguageCode();

        $entityThoughtIds = [];
        foreach ($this->jumpIdsOf($categoryThoughtId) as $jumpId) {
            $candidate = $this->pages[$jumpId] ?? null;
            if (!$candidate || strtolower(trim((string)($candidate['type'] ?? ''))) !== 'course') continue;
            $entityThoughtIds[$jumpId] = true;
        }
        if (!$entityThoughtIds) return [];

        $items = [];
        foreach ($this->pages as $page) {
            if (empty($page['published'])) continue;
            if (strtolower(trim((string)($page['type'] ?? ''))) !== 'course-version') continue;

            $model = $page['entity_model'] ?? null;
            if (!is_array($model) || ($model['role'] ?? '') !== 'localized-version') continue;
            $entityThoughtId = (string)($model['entity_thought_id'] ?? '');
            if ($entityThoughtId === '' || !isset($entityThoughtIds[$entityThoughtId])) continue;

            $code = strtolower(trim((string)($model['language']['code'] ?? '')));
            if ($wanted !== '' && $code !== $wanted) continue;

            $effective = is_array($model['effective_meta'] ?? null) ? $model['effective_meta'] : [];
            $description = trim((string)($effective['description'] ?? $page['summary'] ?? ''));
            $items[] = [
                'title' => (string)($page['title'] ?? $page['thought'] ?? ''),
                'url' => (string)($page['url'] ?? ''),
                'description' => $description,
                'language' => $model['language'] ?? null,
                'entity_id' => (string)($model['entity_id'] ?? ''),
                'course_code' => trim((string)($effective['course-code'] ?? '')),
            ];
        }

        usort($items, static fn(array $a,array $b): int => strnatcasecmp((string)$a['title'], (string)$b['title']));
        return $items;
    }

    private function defaultLanguageCode(): string
    {
        foreach ($this->pages as $page) {
            if (strtolower(trim((string)($page['type'] ?? ''))) !== 'language') continue;
            $raw = strtolower(trim((string)($page['explicit_meta']['default'] ?? '')));
            if (!in_array($raw, ['yes','true','1','on'], true)) continue;
            return strtolower(trim((string)($page['explicit_meta']['code'] ?? '')));
        }
        return '';
    }

    public function localizedContentReport(): array
    {
        $items=[];
        foreach($this->pages as $page){
            $model=$page['entity_model'] ?? null;
            if(!is_array($model) || ($model['role'] ?? '')!=='localized-version') continue;
            $items[]=[
                'thought'=>(string)($page['thought'] ?? ''),
                'title'=>(string)($page['title'] ?? ''),
                'url'=>(string)($page['url'] ?? ''),
                'published'=>(bool)($page['published'] ?? false),
                'type'=>(string)($page['type'] ?? ''),
                'entity_id'=>(string)($model['entity_id'] ?? ''),
                'entity_title'=>(string)($model['entity_title'] ?? ''),
                'language'=>$model['language'] ?? null,
                'categories'=>$model['categories'] ?? [],
                'campaigns'=>$model['campaigns'] ?? [],
                'errors'=>$model['errors'] ?? [],
                'warnings'=>$model['warnings'] ?? [],
            ];
        }
        usort($items,static fn(array $a,array $b):int=>strcmp((string)$a['url'],(string)$b['url']));
        return $items;
    }

    private function relationItems(array $ids, string $sortSpec = '', bool $allowStructural = false): array
    {
        $items = [];
        foreach (array_values(array_unique($ids)) as $id) {
            if (!isset($this->thoughts[$id])) continue;
            $thought = $this->thoughts[$id];
            $page = $this->pages[$id] ?? null;

            // Editorial drafts/private pages must never appear, not even as
            // non-clickable structural relation labels.
            if ($this->editoriallyExcluded($page, $id)) continue;

            $published = $page && !empty($page['published']);

            if (!$published) {
                // Structural normal Thoughts may be useful as context for a
                // direct parent relation (WOW: "Part Of"). They remain labels,
                // never links, and are allowed only when the caller explicitly
                // opts in. Other relation groups retain the strict public-page
                // filter, so page:no Thoughts do not leak into Alongside/Related.
                if (!$allowStructural || !$this->publicStructuralContainer($id)) continue;

                $items[] = [
                    'id' => $id,
                    'title' => (string)($thought['Name'] ?? ''),
                    'url' => null,
                    'published' => false,
                    'structural' => true,
                ];
                continue;
            }

            // Published pages explicitly hidden from navigation are omitted too.
            if(!$this->navigationVisible($page)) continue;

            $items[] = [
                'id' => $id,
                'title' => $page['title'] ?? (string)($thought['Name'] ?? ''),
                'url' => (string)$page['url'],
                'published' => true,
                'structural' => false,
            ];
        }
        return $this->sortRelationItems($items,$sortSpec);
    }

    private function sortRelationItems(array $items, string $sortSpec = ''): array
    {
        $parts=array_values(array_filter(array_map('trim',explode(',',$sortSpec))));
        if($parts){
            usort($items,function(array $a,array $b)use($parts):int{
                $ap=$this->pages[$a['id']]??[];
                $bp=$this->pages[$b['id']]??[];
                foreach($parts as $part){
                    $dir=str_ends_with(strtolower($part),'-desc')?-1:1;
                    $field=(string)preg_replace('/-(asc|desc)$/i','',$part);
                    $av=$this->relationSortField($ap,$a,$field);
                    $bv=$this->relationSortField($bp,$b,$field);
                    $key=strtolower(str_replace('_','-',$field));
                    $cmp=in_array($key,['updated','published-date','publisheddate','feed-date','feeddate','listing-date','listingdate'],true)
                        ? strcmp($av,$bv)
                        : strnatcasecmp($av,$bv);
                    if($cmp!==0)return $dir*$cmp;
                }
                return strnatcasecmp((string)($a['title']??''),(string)($b['title']??''));
            });
            return $items;
        }

        usort($items, function (array $a, array $b): int {
            $ap = $this->pages[$a['id']] ?? null;
            $bp = $this->pages[$b['id']] ?? null;
            $ao = $ap['meta']['order'] ?? null;
            $bo = $bp['meta']['order'] ?? null;
            if ($ao !== null && $bo !== null && (float)$ao !== (float)$bo) return (float)$ao <=> (float)$bo;
            if ($ao !== null && $bo === null) return -1;
            if ($ao === null && $bo !== null) return 1;
            // No explicit order: preserve canonical/source relation order.
            return 0;
        });
        return $items;
    }

    private function relationSortField(array $page,array $item,string $field): string
    {
        $key=strtolower(str_replace('_','-',trim($field)));
        if(in_array($key,['listing-date','listingdate'],true)){
            foreach(['feed_date','feed-date','updated','published_date','published-date'] as $k){
                $v=trim((string)($page[$k]??($page['explicit_meta'][$k]??'')));
                if($v!=='')return $v;
            }
            return '';
        }
        if($key==='title')return (string)($item['title']??$page['title']??'');
        $aliases=[
            'feeddate'=>['feed_date','feed-date'],
            'feed-date'=>['feed_date','feed-date'],
            'publisheddate'=>['published_date','published-date'],
            'published-date'=>['published_date','published-date'],
        ];
        $keys=$aliases[$key]??[$field,str_replace('-','_',$field),str_replace('_','-',$field)];
        foreach($keys as $k){
            if(array_key_exists($k,$page)&&$page[$k]!==null&&$page[$k]!=='')return (string)$page[$k];
            if(isset($page['explicit_meta'])&&is_array($page['explicit_meta'])&&array_key_exists($k,$page['explicit_meta'])&&$page['explicit_meta'][$k]!=='')return (string)$page['explicit_meta'][$k];
        }
        return '';
    }

    /**
     * Resolve direct graph parents to the nearest public parent page(s).
     *
     * Structural page:no / non-published normal Thoughts are transparent:
     * walk through them until a published, navigation-visible ancestor is
     * reached. Editorially excluded branches remain hidden.
     */
    private function publicParentIdsOf(string $thoughtId, array $seen = []): array
    {
        if ($thoughtId === '' || isset($seen[$thoughtId])) return [];
        $seen[$thoughtId] = true;

        $resolved = [];
        foreach ($this->parentIdsOf($thoughtId) as $parentId) {
            if ($parentId === '' || isset($seen[$parentId]) || !isset($this->thoughts[$parentId])) continue;

            $page = $this->pages[$parentId] ?? null;

            // Draft/private/unpublished is editorial state: do not expose it
            // and do not tunnel through that branch.
            if ($this->editoriallyExcluded($page, $parentId)) continue;

            if ($page && !empty($page['published']) && $this->navigationVisible($page)) {
                $resolved[] = $parentId;
                continue;
            }

            // Only ordinary structural Thoughts are transparent. System/
            // organizational Thoughts are not projected as public ancestry.
            if ($this->publicStructuralContainer($parentId)) {
                foreach ($this->publicParentIdsOf($parentId, $seen) as $ancestorId) {
                    $resolved[] = $ancestorId;
                }
            }
        }

        return array_values(array_unique($resolved));
    }

    private function parentIdsOf(string $thoughtId): array
    {
        if ($this->graph !== null) return $this->graph['relations']['parents'][$thoughtId] ?? [];
        $ids = [];
        foreach ($this->links as $link) {
            $relation = (int)($link['Relation'] ?? 0);
            $a = (string)($link['ThoughtIdA'] ?? '');
            $b = (string)($link['ThoughtIdB'] ?? '');
            if ($relation === 1 && $b === $thoughtId) $ids[] = $a;
            if ($relation === 2 && $a === $thoughtId) $ids[] = $b;
        }
        return $ids;
    }

    private function jumpIdsOf(string $thoughtId): array
    {
        if ($this->graph !== null) return $this->graph['relations']['jumps'][$thoughtId] ?? [];
        $ids = [];
        foreach ($this->links as $link) {
            if ((int)($link['Relation'] ?? 0) !== 3) continue;
            $a = (string)($link['ThoughtIdA'] ?? '');
            $b = (string)($link['ThoughtIdB'] ?? '');
            if ($a === $thoughtId) $ids[] = $b;
            elseif ($b === $thoughtId) $ids[] = $a;
        }
        return $ids;
    }

    private function explicitSiblingIdsOf(string $thoughtId): array
    {
        if ($this->graph !== null) return $this->graph['relations']['siblings'][$thoughtId] ?? [];
        $ids = [];
        foreach ($this->links as $link) {
            if ((int)($link['Relation'] ?? 0) !== 4) continue;
            $a = (string)($link['ThoughtIdA'] ?? '');
            $b = (string)($link['ThoughtIdB'] ?? '');
            if ($a === $thoughtId) $ids[] = $b;
            elseif ($b === $thoughtId) $ids[] = $a;
        }
        return $ids;
    }

    private function sortPages(array $items): array
    {
        usort($items, static function (array $a, array $b): int {
            $ao = $a['meta']['order'] ?? null;
            $bo = $b['meta']['order'] ?? null;
            if ($ao !== null && $bo !== null && (float)$ao !== (float)$bo) return (float)$ao <=> (float)$bo;
            if ($ao !== null && $bo === null) return -1;
            if ($ao === null && $bo !== null) return 1;
            // No explicit order: preserve canonical/source order.
            return 0;
        });
        return $items;
    }

    /**
     * Load RP canonical graph schema 1.x directly.
     *
     * This is deliberately source-neutral: nodes become repository thoughts/pages
     * and child/jump relations become the same in-memory navigation maps used by
     * TheBrain-backed projects. No files are materialized below brain/raw.
     */
    private function loadCanonicalGraph(string $file): void
    {
        $raw=(string)file_get_contents($file);
        if(str_starts_with($raw, "\xEF\xBB\xBF")) $raw=substr($raw,3);
        $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($data)) throw new RuntimeException('Canonical graph.json is not an object.');
        $nodes=$data['nodes']??null; $relations=$data['relations']??null;
        if(!is_array($nodes)||!is_array($relations)) throw new RuntimeException('Canonical graph.json must contain nodes and relations arrays.');

        // Imported graphs can be replaced while locally authored pages remain in
        // factory-pages.json. Use the same effective graph as the page editor.
        $data=FactoryPages::merge($data,$this->projectRoot);
        $nodes=$data['nodes']; $relations=$data['relations'];

        $this->canonicalGraphMode=true;
        $parents=[];$children=[];$jumps=[];$siblings=[];
        $homeId=null;$allIds=[];

        foreach($nodes as $node){
            if(!is_array($node)) continue;
            $id=trim((string)($node['id']??'')); if($id==='') continue;
            $title=(string)($node['title']??$id);
            $allIds[$id]=true;
            $sourceKind=(int)($node['sourceKind']??$node['kind']??1);
            $this->thoughts[$id]=['Id'=>$id,'Name'=>$title,'Kind'=>$sourceKind,'Status'=>(string)($node['status']??'')];
            if(!empty($node['home'])) $homeId=$id;
        }
        foreach($relations as $rel){
            if(!is_array($rel)) continue;
            $from=trim((string)($rel['from']??''));$to=trim((string)($rel['to']??''));
            if($from===''||$to===''||!isset($allIds[$from])||!isset($allIds[$to])) continue;
            $type=strtolower(trim((string)($rel['type']??'')));
            if($type==='child'){
                $children[$from][]=$to; $parents[$to][]=$from;
            }elseif($type==='jump'){
                $jumps[$from][]=$to; $jumps[$to][]=$from;
            }
        }
        foreach($parents as $id=>$ps){
            $sib=[];
            foreach($ps as $pid) foreach($children[$pid]??[] as $cid) if($cid!==$id) $sib[]=$cid;
            $siblings[$id]=array_values(array_unique($sib));
        }
        foreach([$parents,$children,$jumps,$siblings] as &$map){ foreach($map as &$ids) $ids=array_values(array_unique($ids)); } unset($map,$ids);

        if($homeId===null){
            foreach(array_keys($allIds) as $id){ if(empty($parents[$id])){$homeId=$id;break;} }
        }
        $this->graph=['rootThoughtId'=>$homeId,'relations'=>['parents'=>$parents,'children'=>$children,'jumps'=>$jumps,'siblings'=>$siblings]];

        foreach($nodes as $node){
            if(!is_array($node)) continue;
            $id=trim((string)($node['id']??'')); if($id===''||!isset($this->thoughts[$id])) continue;
            $pageDefined=!empty($node['pageDefined'])||array_key_exists('url',$node)||!empty($node['home']);
            // Structural typed entities remain available for localization and relationships.
            $entityType=strtolower((string)($node['type']??($node['meta']['type']??'')));
            if(!$pageDefined && !in_array($entityType,['course','language','category','campaign'],true)) continue;

            $explicit=is_array($node['meta']??null)?$node['meta']:[];
            foreach(['language','translation_key','translation-key','language-home','type','template','summary','description','tags','navigation','redirect-from','feed','feed-date','published-date','updated','page-css','page-js','id','status','order','sort'] as $k){
                if(array_key_exists($k,$node) && !array_key_exists($k,$explicit)) $explicit[$k]=$node[$k];
            }
            // RP Navigation Contract: `order` is canonical. `sort` is accepted
            // as a source-facing alias (for example Spreadsheet Source).
            if (!array_key_exists('order', $explicit) && array_key_exists('sort', $explicit)) {
                $explicit['order'] = $explicit['sort'];
            }
            if(!empty($node['home'])) $explicit['home']='true';
            $status = strtolower(trim((string)($node['status'] ?? $explicit['status'] ?? '')));
            if ($status !== '') $explicit['status'] = $status;
            $sourcePublished = $pageDefined && (!empty($node['home']) || !empty($node['published']));
            $canonicalPublished = $this->publicationAllowed($explicit, $sourcePublished, $id);
            $explicit['published']=$canonicalPublished?'true':'false';
            if(array_key_exists('url',$node)) $explicit['url']=(string)$node['url'];

            $url=(string)($node['url']??(!empty($node['home'])?'/':''));
            if($url==='') $url='/'.trim((string)($node['slug']??$id),'/');
            $content=(string)($node['content']??'');
            $format=strtolower(trim((string)($node['contentFormat']??$node['content_format']??'markdown')));
            if($format==='') $format='markdown';
            if ($format==='markdown' && $id==='home' && ($node['factory_text']??null)==='Welcome to your new website.' && $content==='<p>Welcome to your new website.</p>') {
                $format='html';
            }
            $title=(string)($node['title']??$this->thoughts[$id]['Name']);
            $type=(string)($node['type']??$explicit['type']??'page');
            $meta=$explicit;
            $meta['title']=$title;$meta['type']=$type;$meta['url']=$url;
            $meta['published']=$canonicalPublished;$meta['home']=!empty($node['home']);

            $this->pages[$id]=[
                'id'=>$id,'thought'=>$title,'title'=>$title,'type'=>$type,'url'=>$url,
                'summary'=>(string)($node['summary']??$explicit['summary']??$node['description']??$explicit['description']??''),
                'description'=>(string)($node['description']??$explicit['description']??$node['summary']??$explicit['summary']??''),
                'tags'=>$node['tags']??$explicit['tags']??[],
                'feed_date'=>$node['feed-date']??$explicit['feed-date']??null,
                'published_date'=>$node['publishedDate']??$explicit['published-date']??null,
                'updated'=>$node['updated']??$explicit['updated']??null,
                'published'=>$canonicalPublished,
                'markdown'=>$format==='markdown'?$content:'',
                'content'=>$content,'content_format'=>$format,
                'content_source'=>(string)($node['contentSource']??$node['content_source']??''),
                'meta'=>$meta,'explicit_meta'=>$explicit,
                'image'=>$node['image']??null,
                'image_alt'=>(string)($node['imageAlt']??$explicit['image-alt']??''),
                'image_caption'=>(string)($node['imageCaption']??$explicit['image-caption']??''),
                'media_attachments'=>[],'downloads_enabled'=>true,'downloads'=>[],
                'structured_page'=>$node['structuredPage']??$node['structured_page']??null,
            ];
        }
    }

    private function loadPages(): void
    {
        $rootId = $this->rootThoughtId();

        // An explicit `home: yes` in a Note takes precedence over the structural
        // Brain root. Exactly one explicit home is allowed.
        $explicitHomeIds = [];
        foreach ($this->thoughts as $id => $thought) {
            $note = $this->sourceRoot . '/' . $id . '/Notes.md';
            if (!is_file($note)) continue;
            [$candidateMeta] = $this->parseNote((string)file_get_contents($note));
            if (array_key_exists('home', $candidateMeta) && filter_var($candidateMeta['home'], FILTER_VALIDATE_BOOLEAN)) {
                $explicitHomeIds[] = $id;
            }
        }
        if (count($explicitHomeIds) > 1) {
            throw new RuntimeException('More than one Thought has `home: yes`. A Publisher site can have only one homepage.');
        }
        $explicitHomeId = $explicitHomeIds[0] ?? null;

        foreach ($this->thoughts as $id => $thought) {
            $note = $this->sourceRoot . '/' . $id . '/Notes.md';
            $isRoot = $id === $rootId;
            if (!is_file($note) && !$isRoot) continue;
            [$explicit, $markdown] = is_file($note)
                ? $this->parseNote((string)file_get_contents($note))
                : [[], ''];

            // The structural root is the fallback homepage only when no Note
            // explicitly claims home. With an explicit home it remains a
            // structural Thought and is not published as a competing page.
            if ($isRoot && $explicitHomeId === null) {
                $explicit['url'] = '/';
                $explicit['home'] = 'true';
                $explicit['published'] = 'true';
            } elseif ($isRoot && $explicitHomeId !== null && $id !== $explicitHomeId) {
                $explicit['published'] = 'false';
            }

            $derivedUrl = $this->deriveUrl($id);
            $hasPublishableDefinition = ($isRoot && $explicitHomeId === null) || trim($markdown) !== '' || (isset($explicit['url']) && trim((string)$explicit['url']) !== '') || ($id === $explicitHomeId);
            $meta = $this->metadata->resolve($thought, $explicit, $derivedUrl, $hasPublishableDefinition);
            $meta['published'] = $this->publicationAllowed($explicit, (bool)$meta['published'], $id);
            $this->pages[$id] = [
                'id' => $id,
                'thought' => (string)($thought['Name'] ?? ''),
                'title' => (string)$meta['title'],
                'type' => (string)$meta['type'],
                'url' => (string)$meta['url'],
                'summary' => (string)($meta['summary'] ?? $meta['description'] ?? ''),
                'description' => (string)($meta['description'] ?? $meta['summary'] ?? ''),
                'tags' => $meta['tags'] ?? [],
                'feed_date' => $meta['feed-date'] ?? null,
                'published_date' => $meta['published-date'] ?? null,
                'updated' => $meta['updated'] ?? null,
                'published' => (bool)$meta['published'],
                'markdown' => $markdown,
                'meta' => $meta,
                'explicit_meta' => $explicit,
                'image' => $this->thoughtImage($id),
                'image_alt' => trim((string)($explicit['image-alt'] ?? '')),
                'image_caption' => trim((string)($explicit['image-caption'] ?? '')),
                'media_attachments' => $this->thoughtMediaAttachments($id),
                'downloads_enabled' => true,
                'downloads' => $this->thoughtDownloads($id),
            ];
        }
    }

    /**
     * Resolve entity/version inheritance after every Thought Note has been read.
     * This second pass avoids order-dependence while loading the Brain export.
     */
    private function resolveEntityModels(): void
    {
        $entityByStableId=[];
        $typedByThought=[];

        foreach($this->pages as $thoughtId=>$page){
            $type=strtolower(trim((string)($page['type'] ?? '')));
            $typedByThought[$thoughtId]=$type;
            if($type==='' || str_ends_with($type,'-version')) continue;
            $stableId=trim((string)($page['explicit_meta']['id'] ?? ''));
            if($stableId==='') continue;
            // Stable ids must be unambiguous. Keep a collision marker so a
            // localized page fails visibly rather than inheriting randomly.
            if(isset($entityByStableId[$stableId])){
                $entityByStableId[$stableId]=null;
            }else{
                $entityByStableId[$stableId]=$thoughtId;
            }
        }

        foreach(array_keys($this->pages) as $thoughtId){
            $page=$this->pages[$thoughtId];
            $type=strtolower(trim((string)($page['type'] ?? '')));
            if(!str_ends_with($type,'-version')) continue;

            $entityType=substr($type,0,-8); // course-version -> course
            $refKey=$entityType;
            $entityStableId=trim((string)($page['explicit_meta'][$refKey] ?? ''));
            $errors=[];$warnings=[];
            $entityThoughtId=null;$entityPage=null;

            if($entityStableId===''){
                $errors[]="Missing `{$refKey}:` reference for {$type}.";
            }elseif(!array_key_exists($entityStableId,$entityByStableId)){
                $errors[]="Unknown {$entityType} id `{$entityStableId}`.";
            }elseif($entityByStableId[$entityStableId]===null){
                $errors[]="Duplicate {$entityType} id `{$entityStableId}`.";
            }else{
                $entityThoughtId=(string)$entityByStableId[$entityStableId];
                $entityPage=$this->pages[$entityThoughtId] ?? null;
                if(!$entityPage || strtolower((string)($entityPage['type'] ?? ''))!==$entityType){
                    $errors[]="Referenced entity `{$entityStableId}` is not type {$entityType}.";
                    $entityPage=null;
                }
            }

            $languageCandidates=[];
            $versionJumps=$this->jumpIdsOf($thoughtId);
            foreach($versionJumps as $jumpId){
                $jp=$this->pages[$jumpId] ?? null;
                if(!$jp || strtolower((string)($jp['type'] ?? ''))!=='language') continue;
                $locale=trim((string)($jp['explicit_meta']['locale'] ?? ''));
                $code=trim((string)($jp['explicit_meta']['code'] ?? ''));
                if($locale===''){
                    $warnings[]='Connected language has no `locale:` metadata.';
                }
                $languageCandidates[]=[
                    'thought_id'=>$jumpId,
                    'title'=>(string)($jp['title'] ?? $jp['thought'] ?? ''),
                    'code'=>$code,
                    'locale'=>$locale,
                ];
            }
            $language=null;
            if(count($languageCandidates)===1){
                $language=$languageCandidates[0];
            }elseif(count($languageCandidates)===0){
                $warnings[]='No Jump to a `type: language` Thought.';
            }else{
                $errors[]='More than one Language Thought is connected to this localized version.';
            }

            $categories=[];$campaigns=[];$shared=[];
            if($entityPage){
                foreach($this->jumpIdsOf($entityThoughtId) as $jumpId){
                    $related=$this->pages[$jumpId] ?? null;
                    if(!$related) continue;
                    $relatedType=strtolower((string)($related['type'] ?? ''));
                    if(!in_array($relatedType,['category','campaign'],true)) continue;
                    $item=[
                        'thought_id'=>$jumpId,
                        'id'=>trim((string)($related['explicit_meta']['id'] ?? '')),
                        'title'=>(string)($related['title'] ?? $related['thought'] ?? ''),
                        'published'=>(bool)($related['published'] ?? false),
                        'url'=>(!empty($related['published']) ? (string)($related['url'] ?? '') : null),
                    ];
                    if($relatedType==='category') $categories[]=$item; else $campaigns[]=$item;
                }

                // Shared entity metadata can be consumed by future course themes.
                // Version-local metadata wins; routing/publication/version linkage
                // fields are never inherited.
                $reserved=['type','id','url','published','home','title','summary','template','navigation',
                    'redirect-from','page-css','page-js','feed','feed-date','published-date','updated',$refKey];
                foreach((array)($entityPage['explicit_meta'] ?? []) as $key=>$value){
                    if(in_array((string)$key,$reserved,true)) continue;
                    $shared[(string)$key]=$value;
                }
            }
            $effective=$shared;
            foreach((array)($page['explicit_meta'] ?? []) as $key=>$value){
                if(in_array((string)$key,['type',$refKey],true)) continue;
                $effective[(string)$key]=$value;
            }

            $this->pages[$thoughtId]['entity_model']=[
                'role'=>'localized-version',
                'entity_type'=>$entityType,
                'entity_id'=>$entityStableId,
                'entity_thought_id'=>$entityThoughtId,
                'entity_title'=>$entityPage ? (string)($entityPage['title'] ?? $entityPage['thought'] ?? '') : '',
                'language'=>$language,
                'categories'=>$categories,
                'campaigns'=>$campaigns,
                'shared_meta'=>$shared,
                'effective_meta'=>$effective,
                'errors'=>$errors,
                'warnings'=>$warnings,
            ];
        }
    }

    public function linkUrl(string $href, string $basePath = ''): string
    {
        $href = trim($href);
        if ($href === '') return '';

        // External/protocol links and fragments are already complete.
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href) || str_starts_with($href, '//') || str_starts_with($href, '#')) {
            return $href;
        }

        // Root-relative links belong to this site, whether or not they are Brain pages.
        if (str_starts_with($href, '/')) {
            $base = rtrim($basePath, '/');
            if ($base === '') return $href;
            return $base . $href;
        }

        // Ordinary relative links retain normal web semantics.
        return $href;
    }

    public function contentLinkUrl(array $page, string $href, string $basePath = ''): string
    {
        $href = trim($href);
        if ($href === '') return '';

        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href) || str_starts_with($href, '//') || str_starts_with($href, '#')) {
            return $href;
        }

        // site-assets/documents is a source/import convention only. ProductionBuilder
        // deliberately publishes those files under the canonical /documents/ URL,
        // so old root-relative links must be rewritten as well. Previously they
        // returned early here and survived into generated pages as broken 404 links.
        if (preg_match('~^/site-assets/documents(?:/|$)~i', $href)) {
            $href = preg_replace('~^/site-assets/documents(?=/|$)~i', '/documents', $href, 1) ?? $href;
        }

        if (str_starts_with($href, '/')) return $this->linkUrl($href, $basePath);

        $path = (string)(parse_url($href, PHP_URL_PATH) ?: $href);
        $path = str_replace('\\', '/', rawurldecode(trim($path)));
        if ($path !== '' && !str_contains($path, '..')) {
            $audited = $this->canonicalAuditedAssetUrl($page, $path, 'download', $basePath);
            if ($audited !== null) return $audited;
            $canonical = $this->canonicalPublicAssetUrl($path, 'download', $basePath);
            if ($canonical !== null) return $canonical;
        }
        return $this->linkUrl($href, $basePath);
    }

    /**
     * Resolve a canonical-project asset to a stable public project URL.
     * Canonical graph projects do not depend on brain/raw attachment folders:
     * migrated/native assets live in project-owned public trees such as
     * images/, media/ and site-assets/ and are copied verbatim by ProductionBuilder.
     */
    private function canonicalPublicAssetUrl(string $relativePath, string $kind, string $basePath = ''): ?string
    {
        if (!$this->canonicalGraphMode) return null;

        $relativePath = str_replace('\\', '/', trim(rawurldecode($relativePath)));
        if ($relativePath === '' || str_contains($relativePath, '..') || str_starts_with($relativePath, '/')) return null;

        $relativePath = ltrim($relativePath, '/');
        $name = basename($relativePath);
        $candidates = [];

        if ($kind === 'image') {
            $candidates = [
                'images/' . $relativePath,
                'images/social/' . $relativePath,
                'media/images/' . $relativePath,
                'site-assets/images/' . $relativePath,
                'site-assets/' . $relativePath,
            ];
            $searchRoots = ['images', 'media/images', 'site-assets/images'];
        } else {
            $candidates = [];
            if (preg_match('~^(?:media|documents|site-assets)/~i', $relativePath)) {
                $candidates[] = $relativePath;
            }
            $candidates = array_merge($candidates, [
                'site-assets/documents/' . $relativePath,
                'documents/' . $relativePath,
                'media/' . $relativePath,
                'site-assets/' . $relativePath,
            ]);
            $searchRoots = ['site-assets/documents', 'documents', 'media'];
        }

        foreach ($candidates as $candidate) {
            $candidate = str_replace('\\', '/', $candidate);
            if (is_file($this->projectRoot . '/' . $candidate)) {
                return rtrim($basePath, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $candidate)));
            }
        }

        // Migration-friendly fallback: old Notes often contain only a basename
        // while the migrated site keeps that file in a subdirectory (for example
        // images/social/ai-voice.webp). Resolve only when the basename is unique,
        // so RP never silently picks an ambiguous asset.
        $matches = [];
        foreach ($searchRoots as $rootRel) {
            $root = $this->projectRoot . '/' . $rootRel;
            if (!is_dir($root)) continue;
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $item) {
                if (!$item->isFile() || strcasecmp($item->getFilename(), $name) !== 0) continue;
                $full = str_replace('\\', '/', $item->getPathname());
                $project = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
                if (!str_starts_with($full, $project . '/')) continue;
                $matches[] = substr($full, strlen($project) + 1);
            }
        }
        $matches = array_values(array_unique($matches));
        if (count($matches) !== 1) return null;

        return rtrim($basePath, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $matches[0])));
    }

    /**
     * Resolve a stale canonical image name against image references that were
     * preserved in migrated page content.  Existing-site migrations can carry
     * image metadata from the source graph whose filename differs from the
     * actual public asset (for example ai-voice.webp vs essay-aivoice.webp).
     *
     * This fallback is deliberately conservative: it considers only files that
     * are explicitly referenced by this page's migrated content and that exist
     * in a project-owned image tree.  It never searches the original source
     * website and never guesses across unrelated pages.
     */
    private function canonicalMigratedPageImageUrl(array $page, string $relativePath, string $basePath = ''): ?string
    {
        if (!$this->canonicalGraphMode) return null;

        $content = (string)($page['content'] ?? '');
        if ($content === '') return null;

        $refs = [];
        if (preg_match_all('~(?:src\\s*=\\s*["\\\']|url\\(\\s*["\\\']?)(/images/[^"\\\')\\s>]+)~i', $content, $m)) {
            foreach ($m[1] as $ref) {
                $ref = rawurldecode(html_entity_decode((string)$ref, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $ref = preg_replace('~[?#].*$~', '', $ref) ?? $ref;
                if (!preg_match('~\\.(?:png|jpe?g|gif|webp|svg)$~i', $ref)) continue;
                $refs[] = ltrim(substr($ref, strlen('/images/')), '/');
            }
        }
        $refs = array_values(array_unique(array_filter($refs, static fn(string $v): bool => $v !== '')));
        if (!$refs) return null;

        $existing = [];
        foreach ($refs as $ref) {
            foreach (['images/' . $ref, 'site-assets/images/' . $ref] as $candidate) {
                if (is_file($this->projectRoot . '/' . $candidate)) {
                    $existing[$candidate] = true;
                    break;
                }
            }
        }
        $existing = array_keys($existing);
        if (!$existing) return null;
        if (count($existing) === 1) {
            return rtrim($basePath, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $existing[0])));
        }

        $normalise = static function(string $value): string {
            $stem = strtolower(pathinfo(basename($value), PATHINFO_FILENAME));
            return preg_replace('~[^a-z0-9]+~', '', $stem) ?? $stem;
        };
        $requested = $normalise($relativePath);
        $slug = $normalise((string)basename(trim((string)($page['url'] ?? ''), '/')));
        $title = $normalise((string)($page['title'] ?? ''));

        $best = null; $bestScore = -1; $tie = false;
        foreach ($existing as $candidate) {
            $name = $normalise($candidate);
            $base = strtolower(pathinfo(basename($candidate), PATHINFO_FILENAME));
            $generic = preg_match('~^(?:page|slide|background|bg)[-_]~', $base) === 1;
            $score = $generic ? -20 : 0;
            if ($requested !== '' && $name === $requested) $score += 200;
            elseif ($requested !== '' && (str_contains($name, $requested) || str_contains($requested, $name))) $score += 120;
            if ($slug !== '' && str_contains($name, $slug)) $score += 80;
            if ($title !== '' && str_contains($name, $title)) $score += 50;

            if ($score > $bestScore) { $best = $candidate; $bestScore = $score; $tie = false; }
            elseif ($score === $bestScore) { $tie = true; }
        }
        if ($best === null || $tie || $bestScore <= 0) return null;

        return rtrim($basePath, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $best)));
    }

    /** Resolve a pre-audited canonical asset mapping written by resolve-project-assets.php. */
    private function canonicalAuditedAssetUrl(array $page, string $relativePath, string $kind, string $basePath = ''): ?string
    {
        if (!$this->canonicalGraphMode) return null;
        $mapFile = $this->projectRoot . '/storage/rp/asset-map.json';
        if (!is_file($mapFile)) return null;
        static $cache = [];
        $key = str_replace('\\', '/', $mapFile);
        if (!array_key_exists($key, $cache)) {
            $decoded = json_decode((string)file_get_contents($mapFile), true);
            $cache[$key] = is_array($decoded) ? $decoded : [];
        }
        $data = $cache[$key];
        $nodeId = (string)($page['id'] ?? '');
        $requested = str_replace('\\', '/', trim(rawurldecode($relativePath)));
        $entries = (array)($data['mappings'][$kind][$nodeId] ?? []);
        $resolved = $entries[$requested] ?? $entries[basename($requested)] ?? null;
        if (!is_string($resolved) || $resolved === '') return null;
        $resolved = ltrim(str_replace('\\', '/', $resolved), '/');
        if (str_contains($resolved, '..')) return null;
        $websiteFolder=WebsiteWorkspace::folder($this->projectRoot);
        if(!is_file($this->projectRoot.'/'.$resolved)&&($websiteFolder===''||!is_file($websiteFolder.'/'.$resolved)))return null;
        return rtrim($basePath, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $resolved)));
    }

    public function mediaUrl(array $page, string $relativePath, string $basePath = ''): string
    {
        $relativePath = str_replace('\\', '/', trim($relativePath));
        if ($relativePath === '' || str_contains($relativePath, '..')) return '';
        if (preg_match('~^(?:https?:)?//~i', $relativePath)) return $relativePath;

        // Brain attachment compatibility: older/existing Notes may contain a
        // site-root image path (for example /Extra/images/photo.webp). If an
        // attachment with the same filename was published for this Thought,
        // prefer the BWP-managed copy. Root-relative paths that do not match a
        // Brain attachment remain untouched.
        if (str_starts_with($relativePath, '/')) {
            // Migration compatibility: an existing site may have been hosted in a
            // subfolder named after the BWP project (e.g. /Extra/images/...).
            // In BWP Preview that project folder itself is the document root.
            $projectSlug = basename($this->projectRoot);
            $legacyPrefix = '/' . $projectSlug . '/';
            if (strncasecmp($relativePath, $legacyPrefix, strlen($legacyPrefix)) === 0) {
                $candidate = '/' . ltrim(substr($relativePath, strlen($legacyPrefix)), '/');
                $candidateFile = $this->projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($candidate, '/'));
                if (is_file($candidateFile)) $relativePath = $candidate;
            }
            $attachmentName = basename(parse_url($relativePath, PHP_URL_PATH) ?: $relativePath);
            $attachmentExt = strtolower(pathinfo($attachmentName, PATHINFO_EXTENSION));
            if ($attachmentName !== '' && in_array($attachmentExt, ['png','jpg','jpeg','gif','webp','svg'], true)) {
                $publicRelative = 'media/images/' . $this->mediaPagePath($page) . '/' . $attachmentName;
                $publicFile = $this->projectRoot . '/' . str_replace('/', DIRECTORY_SEPARATOR, $publicRelative);
                if (is_file($publicFile)) {
                    return rtrim($basePath, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $publicRelative)));
                }
            }
            return $relativePath;
        }

        // Exact current website files win over stale audit aliases and wrappers.
        $websiteFolder=WebsiteWorkspace::folder($this->projectRoot);
        if($websiteFolder!==''&&!str_starts_with($relativePath,'@')){
            $requested=ltrim($relativePath,'/');
            $candidates=preg_match('~^(?:images|site-assets|media)/~i',$requested)?[$requested]:['images/'.$requested];
            foreach($candidates as $candidate)if(is_file($websiteFolder.'/'.$candidate))return rtrim($basePath,'/').'/'.implode('/',array_map('rawurlencode',explode('/',$candidate)));
        }

        $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        if (in_array($ext, ['png','jpg','jpeg','gif','webp','svg'], true)) {
            $publicRelative = 'media/images/' . $this->mediaPagePath($page) . '/' . $relativePath;
            $publicFile = $this->projectRoot . '/' . str_replace('/', DIRECTORY_SEPARATOR, $publicRelative);
            if (is_file($publicFile)) {
                return rtrim($basePath, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $publicRelative)));
            }
        }

        // Explicit project image paths must win over persisted migration aliases.
        // An audit can retain an old wrapper image under a newly requested name.
        // Check exact paths only here; keep audited and unique-name fallbacks below.
        if ($this->canonicalGraphMode) {
            $exactCandidates = ['images/' . $relativePath];
            if (preg_match('~^(?:images|media/images|site-assets)/~i', $relativePath)) {
                array_unshift($exactCandidates, $relativePath);
            }
            foreach ($exactCandidates as $candidate) {
                if (is_file($this->projectRoot . '/' . $candidate)) {
                    return rtrim($basePath, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $candidate)));
                }
            }
        }

        // Prefer the deterministic mapping produced by the full pre-build asset audit.
        $auditedAsset = $this->canonicalAuditedAssetUrl($page, $relativePath, 'image', $basePath);
        if ($auditedAsset !== null) return $auditedAsset;

        // Canonical/native projects resolve migrated assets from project-owned
        // public asset trees rather than inventing a brain/raw runtime URL.
        $canonicalAsset = $this->canonicalPublicAssetUrl($relativePath, 'image', $basePath);
        if ($canonicalAsset !== null) return $canonicalAsset;

        // Existing-site migration fallback: if canonical image metadata has a
        // stale filename, resolve it only against image references preserved in
        // this page's own migrated content.
        $migratedAsset = $this->canonicalMigratedPageImageUrl($page, $relativePath, $basePath);
        if ($migratedAsset !== null) return $migratedAsset;

        // Compatibility fallback for an older TheBrain snapshot that has not yet
        // run through MediaProcessor. In canonical mode an unresolved reference
        // intentionally remains an _brain-media URL so the fail-safe production
        // build reports the exact missing asset instead of silently omitting it.
        return rtrim($basePath, '/') . '/_brain-media/' . rawurlencode((string)$page['id']) . '/' .
            implode('/', array_map('rawurlencode', explode('/', $relativePath)));
    }

    public function downloadUrl(array $page, string $relativePath, string $basePath = ''): string
    {
        $relativePath = str_replace('\\', '/', trim($relativePath));
        if ($relativePath === '' || str_contains($relativePath, '..')) return '';

        $auditedAsset = $this->canonicalAuditedAssetUrl($page, $relativePath, 'download', $basePath);
        if ($auditedAsset !== null) return $auditedAsset;

        $canonicalAsset = $this->canonicalPublicAssetUrl($relativePath, 'download', $basePath);
        if ($canonicalAsset !== null) return $canonicalAsset;

        return rtrim($basePath, '/') . '/_brain-download/' . rawurlencode((string)$page['id']) . '/' .
            implode('/', array_map('rawurlencode', explode('/', $relativePath)));
    }

    public function downloadFile(string $thoughtId, string $relativePath): ?array
    {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $thoughtId)) return null;
        $page = $this->pages[$thoughtId] ?? null;
        if (!$page || empty($page['published']) || empty($page['downloads_enabled'])) return null;

        $relativePath = rawurldecode($relativePath);
        $relativePath = str_replace('\\', '/', $relativePath);
        if ($relativePath === '' || str_contains($relativePath, '..') || str_starts_with($relativePath, '/')) return null;

        $allowed = null;
        foreach ((array)($page['downloads'] ?? []) as $download) {
            if ((string)($download['location'] ?? '') === $relativePath) { $allowed = $download; break; }
        }
        if ($allowed === null) return null;

        $base = realpath($this->sourceRoot . '/' . $thoughtId);
        $file = realpath($this->sourceRoot . '/' . $thoughtId . '/' . $relativePath);
        if ($base === false || $file === false || !is_file($file)) return null;
        if (!str_starts_with($file, $base . DIRECTORY_SEPARATOR)) return null;
        return ['file' => $file, 'name' => (string)($allowed['name'] ?? basename($file))];
    }

    public function mediaFile(string $thoughtId, string $relativePath): ?string
    {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $thoughtId)) return null;
        $relativePath = rawurldecode($relativePath);
        $relativePath = str_replace('\\', '/', $relativePath);
        if ($relativePath === '' || str_contains($relativePath, '..') || str_starts_with($relativePath, '/')) return null;
        $base = realpath($this->sourceRoot . '/' . $thoughtId);
        $file = realpath($this->sourceRoot . '/' . $thoughtId . '/' . $relativePath);
        if ($base === false || $file === false || !is_file($file)) return null;
        if (!str_starts_with($file, $base . DIRECTORY_SEPARATOR)) return null;
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!in_array($ext, ['png','jpg','jpeg','gif','webp','svg'], true)) return null;
        return $file;
    }


    public function publishedMediaUrl(array $page, string $type, string $relativePath, string $basePath = ''): string
    {
        $relativePath = str_replace('\\', '/', trim($relativePath));
        if ($relativePath === '' || str_contains($relativePath, '..')) return '';
        if (!in_array($type, ['audio','video'], true)) return '';
        $publicRelative = 'media/' . $type . '/' . $this->mediaPagePath($page) . '/' . $relativePath;
        $publicFile = $this->projectRoot . '/' . str_replace('/', DIRECTORY_SEPARATOR, $publicRelative);
        if (!is_file($publicFile)) return '';
        return rtrim($basePath, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $publicRelative)));
    }

    private function thoughtMediaAttachments(string $thoughtId): array
    {
        $items = [];
        foreach ($this->attachments as $a) {
            if ((string)($a['SourceId'] ?? '') !== $thoughtId) continue;
            $location = str_replace('\\', '/', trim((string)($a['Location'] ?? '')));
            if ($location === '' || strcasecmp($location, 'Notes.md') === 0 || str_starts_with($location, '.data/')) continue;
            $ext = strtolower(pathinfo($location, PATHINFO_EXTENSION));
            $type = in_array($ext, ['mp3','m4a','ogg','wav'], true) ? 'audio' : (in_array($ext, ['mp4','webm'], true) ? 'video' : '');
            if ($type === '') continue;
            if (!is_file($this->sourceRoot . '/' . $thoughtId . '/' . $location)) continue;
            $items[] = ['name' => trim((string)($a['Name'] ?? '')) ?: basename($location), 'location' => $location, 'extension' => $ext, 'type' => $type];
        }
        return $items;
    }

    private function thoughtDownloads(string $thoughtId): array
    {
        $items = [];
        $allowedExtensions = ['pdf','zip','docx','xlsx','txt'];
        foreach ($this->attachments as $a) {
            if ((string)($a['SourceId'] ?? '') !== $thoughtId) continue;
            $location = str_replace('\\', '/', trim((string)($a['Location'] ?? '')));
            if ($location === '' || strcasecmp($location, 'Notes.md') === 0) continue;
            if (str_starts_with($location, '.data/')) continue;
            $ext = strtolower(pathinfo($location, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExtensions, true)) continue;
            $file = $this->sourceRoot . '/' . $thoughtId . '/' . $location;
            if (!is_file($file)) continue;
            $name = trim((string)($a['Name'] ?? ''));
            if ($name === '') $name = basename($location);
            $items[] = [
                'name' => $name,
                'location' => $location,
                'extension' => $ext,
                'size' => filesize($file) ?: 0,
            ];
        }
        usort($items, static fn(array $a, array $b): int => strnatcasecmp((string)$a['name'], (string)$b['name']));
        return $items;
    }

    private function metaBool(mixed $value): bool
    {
        if (is_bool($value)) return $value;
        if (is_int($value)) return $value !== 0;
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }

    private function thoughtImage(string $thoughtId): ?string
    {
        // TheBrain explicitly identifies the Thought image in ThoughtIconInfo.
        // Format observed in exports: 2:filename.ext:...
        $thought = $this->thoughts[$thoughtId] ?? null;
        $iconInfo = is_array($thought) ? trim((string)($thought['ThoughtIconInfo'] ?? '')) : '';
        if ($iconInfo !== '') {
            $parts = explode(':', $iconInfo);
            $candidate = trim((string)($parts[1] ?? ''));
            if ($candidate !== '') {
                $candidate = str_replace('\\', '/', $candidate);
                $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
                if (in_array($ext, ['png','jpg','jpeg','gif','webp','svg'], true)
                    && is_file($this->sourceRoot . '/' . $thoughtId . '/' . $candidate)) {
                    return $candidate;
                }
            }
        }

        // Compatibility fallback for exports without usable ThoughtIconInfo.
        foreach ($this->attachments as $a) {
            if ((string)($a['SourceId'] ?? '') !== $thoughtId) continue;
            $location = (string)($a['Location'] ?? '');
            if ($location === '' || strcasecmp($location, 'Notes.md') === 0) continue;
            $ext = strtolower(pathinfo($location, PATHINFO_EXTENSION));
            if (!in_array($ext, ['png','jpg','jpeg','gif','webp','svg'], true)) continue;
            if (str_starts_with(str_replace('\\','/',$location), '.data/md-images/')) continue;
            return $location;
        }
        return null;
    }

    private function deriveUrl(string $id): string
    {
        $root = $this->rootThoughtId();
        if ($id === $root) return '/';
        $segments = [];
        $current = $id;
        $guard = 0;
        while ($current !== $root && $guard++ < 100) {
            $thought = $this->thoughts[$current] ?? null;
            if (!$thought) break;
            $segments[] = $this->slugify((string)($thought['Name'] ?? 'page'));
            $parent = $this->parentOf($current);
            if ($parent === null) break;
            $current = $parent;
        }
        $segments = array_reverse(array_filter($segments));
        return '/' . implode('/', $segments) . '/';
    }

    private function parentOf(string $childId): ?string
    {
        $parents = $this->parentIdsOf($childId);
        return $parents[0] ?? null;
    }

    private function slugify(string $name): string
    {
        $name = trim($name);
        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
            if (is_string($ascii) && $ascii !== '') $name = $ascii;
        }
        $name = strtolower($name);
        $name = preg_replace('/[^a-z0-9]+/', '-', $name) ?? $name;
        $name = trim($name, '-');
        return $name !== '' ? $name : 'page';
    }

    private function parseNote(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        // legacyBreakNormalized: old WOW/TheBrain metadata sometimes used <br> inside META blocks.
        $text = preg_replace('~<br\s*/?>~i', "\n", $text) ?? $text;
        $meta = [];
        $markdown = $text;

        $parseLines = static function (string $block, array &$target): void {
            // Legacy TheBrain rich-text exports may serialize line breaks as <br>.
            $block = preg_replace('~<br\s*/?>~i', "\n", $block) ?? $block;

            foreach (preg_split('/\R/', $block) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || strcasecmp($line, 'META') === 0) continue;
                if (!preg_match('/^([A-Za-z0-9_-]+)\s*:\s*(.*)$/', $line, $kv)) continue;

                $key = strtolower(trim($kv[1]));
                $value = trim($kv[2]);

                if (
                    (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                    (str_starts_with($value, "'") && str_ends_with($value, "'"))
                ) {
                    $value = substr($value, 1, -1);
                }

                // WOW legacy metadata used `published: YYYY-MM-DD` as the
                // publication date and `status: published` as publication state.
                if ($key === 'published' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $target['published-date'] = $value;
                    continue;
                }
                if ($key === 'status') {
                    $status = strtolower($value);
                    if (in_array($status, ['published','publish','public'], true)) {
                        $target['published'] = 'yes';
                    } elseif (in_array($status, ['draft','unpublished','private'], true)) {
                        $target['published'] = 'no';
                    }
                    $target['status'] = $value;
                    continue;
                }

                $target[$key] = $value;
            }
        };

        // Current BWP frontmatter:
        //
        // ---
        // url: /example/
        // title: Example
        // ---
        // content
        if (preg_match('/\A---\s*\R(.*?)\R---\s*(?:\R|\z)(.*)\z/s', $text, $m)) {
            $parseLines($m[1], $meta);
            $markdown = trim($m[2]);
            return [$meta, $markdown];
        }

        /*
         * Legacy WOW Notes:
         *
         * url: /content/project/colophon
         * ---
         * META
         * title: Colophon
         * ...
         * ---
         * <optional content>
         *
         * The explicit preamble is part of the metadata block. In particular,
         * explicit `url:` must always win over a URL derived from Brain structure.
         */
        if (preg_match('/\A\s*(.*?)\R---\s*\R\s*META\s*\R(.*?)\R---\s*(?:\R|\z)?(.*)\z/is', $text, $m)) {
            $preamble = preg_replace('~<br\s*/?>~i', "\n", $m[1]) ?? $m[1];

            // Only accept this as legacy metadata when the preamble contains
            // metadata-like lines (or whitespace) rather than arbitrary content.
            $validPreamble = true;
            foreach (preg_split('/\R/', $preamble) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') continue;
                if (!preg_match('/^[A-Za-z0-9_-]+\s*:/', $line)) {
                    $validPreamble = false;
                    break;
                }
            }

            if ($validPreamble) {
                $parseLines($preamble, $meta);
                $parseLines($m[2], $meta);
                $markdown = trim($m[3]);

                // A trailing editor placeholder is not page content.
                if (preg_match('~^(?:<br\s*/?>\s*)+$~i', $markdown)) $markdown = '';

                return [$meta, $markdown];
            }
        }

        return [$meta, $markdown];
    }

    private function readNdjson(string $file): array
    {
        if (!is_file($file)) return [];
        $rows = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
            $row = json_decode($line, true);
            if (is_array($row)) $rows[] = $row;
        }
        return $rows;
    }

    private function rootThoughtId(): ?string
    {
        if ($this->graph !== null && !empty($this->graph['rootThoughtId'])) return (string)$this->graph['rootThoughtId'];
        $childIds = [];
        foreach ($this->links as $link) if (($link['Meaning'] ?? null) === 1) $childIds[(string)$link['ThoughtIdB']] = true;
        foreach ($this->thoughts as $id => $thought) {
            if (($thought['Kind'] ?? null) === 1 && !isset($childIds[$id])) return $id;
        }
        return null;
    }

    private function childrenOf(string $parentId): array
    {
        if ($this->graph !== null) return $this->graph['relations']['children'][$parentId] ?? [];
        $ids = [];
        foreach ($this->links as $link) {
            $relation = (int)($link['Relation'] ?? 0);
            $a = (string)($link['ThoughtIdA'] ?? '');
            $b = (string)($link['ThoughtIdB'] ?? '');
            if ($relation === 1 && $a === $parentId) $ids[] = $b;
            if ($relation === 2 && $b === $parentId) $ids[] = $a;
        }
        return array_values(array_unique($ids));
    }

    /**
     * True only for ordinary TheBrain projects that RP imported without RP Meta.
     */
    private function isContentOnlyTheBrainGraph(): bool
    {
        if (!$this->canonicalGraphMode) return false;

        $file = $this->projectRoot . '/graph.json';
        if (!is_file($file)) return false;

        try {
            $raw = (string)file_get_contents($file);
            if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return false;
        }

        return strtolower(trim((string)($data['source']['type'] ?? ''))) === 'thebrain'
            && strtolower(trim((string)($data['source']['mode'] ?? ''))) === 'content-only';
    }

    /**
     * A normal TheBrain Thought (Kind 1) may participate in public site
     * structure. TheBrain system/organizational Thoughts remain transparent.
     */
    private function publicStructuralContainer(string $thoughtId): bool
    {
        if (!isset($this->thoughts[$thoughtId])) return false;
        return (int)($this->thoughts[$thoughtId]['Kind'] ?? 1) === 1;
    }

    private function normaliseUrl(string $url): string
    {
        $url = '/' . trim($url, '/');
        return $url === '/' ? '/' : $url . '/';
    }
}
