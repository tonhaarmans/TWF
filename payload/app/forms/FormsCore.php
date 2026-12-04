<?php
declare(strict_types=1);

/**
 * BWP Forms Core 0.5b
 *
 * Generic business-form backend:
 * - POST only
 * - CSRF token
 * - honeypot
 * - session rate limiting
 * - strict field allow-list and validation
 * - persistent NDJSON storage outside the public site tree
 * - stable CSV export
 * - notification mail + optional confirmation mail
 * - no database required
 */
final class BwpFormsCore
{
    private static array $mailDiagnostic = [];

    public const SCHEMA_VERSION = '1.0';

    private const ADMIN_IDLE_TIMEOUT = 1800;

    private static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;

        $secure = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();
    }

    private static function adminAuthenticated(): bool
    {
        self::startSession();
        if (empty($_SESSION['bwp_export_authenticated'])) return false;

        $now = time();
        $last = (int)($_SESSION['bwp_export_last_activity'] ?? 0);
        if ($last <= 0 || ($now - $last) > self::ADMIN_IDLE_TIMEOUT) {
            unset(
                $_SESSION['bwp_export_authenticated'],
                $_SESSION['bwp_export_authenticated_at'],
                $_SESSION['bwp_export_last_activity']
            );
            return false;
        }

        $_SESSION['bwp_export_last_activity'] = $now;
        return true;
    }

    private static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store, private');
    }

    public static function token(): string
    {
        self::startSession();
        if (empty($_SESSION['bwp_csrf'])) $_SESSION['bwp_csrf'] = bin2hex(random_bytes(24));
        return (string)$_SESSION['bwp_csrf'];
    }

    public static function handle(array $cfg, string $projectRoot): never
    {
        self::startSession();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') self::go('/', 'method');

        $success = self::path((string)($_POST['_success'] ?? '/_bwp/forms/success'));
        $failure = self::path((string)($_POST['_failure'] ?? '/'));

        $tok = (string)($_POST['_csrf'] ?? '');
        if ($tok === '' || !hash_equals((string)($_SESSION['bwp_csrf'] ?? ''), $tok)) {
            self::go($failure, 'csrf');
        }

        // Honeypot: pretend success so bots get no useful signal.
        if (trim((string)($_POST['website'] ?? '')) !== '') self::go($success, 'ok');

        $now = time();
        $hits = array_values(array_filter(
            (array)($_SESSION['bwp_hits'] ?? []),
            static fn($t) => is_int($t) && $t > $now - 600
        ));
        if (count($hits) >= 5) self::go($failure, 'rate');
        $hits[] = $now;
        $_SESSION['bwp_hits'] = $hits;

        $formName = (string)($_POST['_form'] ?? '');
        $def = $cfg['forms'][$formName] ?? null;
        if (!is_array($def)) self::go($failure, 'form');

        $clean = [];
        foreach ((array)($def['fields'] ?? []) as $key => $rules) {
            if (!preg_match('/^[A-Za-z0-9_-]+$/', (string)$key)) continue;
            $rules = (array)$rules;
            $value = trim((string)($_POST[$key] ?? ''));

            if (!empty($rules['required']) && $value === '') self::go($failure, 'required');
            if (($rules['type'] ?? '') === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                self::go($failure, 'email');
            }
            $max = max(1, min(10000, (int)($rules['max'] ?? 2000)));
            if (strlen($value) > $max) self::go($failure, 'length');
            $min = max(0, min($max, (int)($rules['min'] ?? 0)));
            if ($value !== '' && $min > 0 && strlen($value) < $min) self::go($failure, 'minlength');

            $clean[(string)$key] = $value;
        }

        $record = self::makeRecord($formName, $clean);
        self::store($projectRoot, $record);

        // Mail failure must not destroy the registration: storage is authoritative.
        self::$mailDiagnostic = [];
        $mailOk = self::notify($cfg, $def, $record);
        self::writeMailDiagnostic($projectRoot, $record, $cfg, $mailOk);
        self::confirm($cfg, $def, $record);

        unset($_SESSION['bwp_csrf']);
        self::go($success, $mailOk ? 'ok' : 'stored');
    }

    private static function formsUrl(string $route = ''): string
    {
        $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
        $marker = '/_bwp/forms';
        $pos = strpos($path, $marker);
        $base = $pos === false ? $marker : substr($path, 0, $pos) . $marker;
        return rtrim($base, '/') . ($route !== '' ? '/' . ltrim($route, '/') : '');
    }

    public static function ensureStorage(string $projectRoot): string
    {
        return self::storageFile($projectRoot);
    }

    /**
     * Canonical RP moderation states.
     * Legacy records remain readable without being rewritten:
     * new -> pending, approved -> publish, rejected -> private.
     */
    private static function moderationStatus(array $row): string
    {
        $status = strtolower(trim((string)($row['status'] ?? 'pending')));
        return match ($status) {
            'publish', 'approved' => 'publish',
            'private', 'rejected' => 'private',
            'pending', 'new', '' => 'pending',
            default => 'pending',
        };
    }

    /** Local Preview inspection/moderation only. Nothing here is part of the public site. */
    public static function localSubmissions(array $cfg, string $projectRoot): never
    {
        self::startSession();
        self::securityHeaders();
        header('X-Robots-Tag: noindex, nofollow');

        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $token = (string)($_POST['_csrf'] ?? '');
            if ($token === '' || !hash_equals(self::token(), $token)) {
                http_response_code(400);
                header('Content-Type: text/plain; charset=UTF-8');
                echo "Invalid or expired form token.";
                exit;
            }

            $id = trim((string)($_POST['registration_id'] ?? ''));
            $action = strtolower(trim((string)($_POST['action'] ?? '')));
            $allowed = ['publish' => 'publish', 'private' => 'private', 'pending' => 'pending', 'delete' => 'delete'];

            if ($id === '' || !isset($allowed[$action])) {
                http_response_code(400);
                header('Content-Type: text/plain; charset=UTF-8');
                echo "Invalid moderation request.";
                exit;
            }

            self::moderateLocalSubmission($projectRoot, $id, $allowed[$action]);

            $returnStatus = strtolower(trim((string)($_POST['return_status'] ?? 'all')));
            if (!in_array($returnStatus, ['all','pending','publish','private'], true)) $returnStatus = 'all';
            $location = self::formsUrl('submissions') . ($returnStatus !== 'all' ? '?status=' . rawurlencode($returnStatus) : '');
            header('Location: ' . $location, true, 303);
            exit;
        }

        header('Content-Type: text/html; charset=UTF-8');

        $rows = self::readRecords($projectRoot);
        foreach ($rows as $row) {
            if ((string)($row['form'] ?? '') === 'reader-reflection') {
                self::writeApprovedReflectionsSnapshot($projectRoot, $rows);
                break;
            }
        }
        $filter = strtolower(trim((string)($_GET['status'] ?? 'all')));
        if (!in_array($filter, ['all','pending','publish','private'], true)) $filter = 'all';

        $counts = ['all' => count($rows), 'pending' => 0, 'publish' => 0, 'private' => 0];
        foreach ($rows as $row) {
            $status = self::moderationStatus($row);
            $counts[$status]++;
        }

        $visible = array_values(array_filter($rows, static function(array $row) use ($filter): bool {
            if ($filter === 'all') return true;
            return self::moderationStatus($row) === $filter;
        }));
        $visible = array_reverse($visible);

        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<meta name="generator" content="TransLucid Web Factory"><title>Reader Reflections Inbox</title>';
        echo '<style>
        :root{font-family:system-ui,-apple-system,Segoe UI,sans-serif;color:#20242a;background:#f4f5f7}
        *{box-sizing:border-box}body{margin:0}main{max-width:1180px;margin:36px auto;padding:0 20px}
        h1{margin:0 0 4px}.muted{color:#66707a}.toolbar{display:flex;flex-wrap:wrap;gap:8px;margin:24px 0}
        .filter{display:inline-flex;gap:7px;align-items:center;text-decoration:none;color:#25313c;background:#fff;border:1px solid #d6d9dd;border-radius:999px;padding:7px 12px}
        .filter.active{font-weight:700;border-color:#586574}.count{font-variant-numeric:tabular-nums;color:#65717c}
        .table-wrap{overflow:auto;background:#fff;border:1px solid #d8dce0;border-radius:10px}
        table{width:100%;border-collapse:collapse;min-width:820px}th,td{text-align:left;padding:11px 12px;border-bottom:1px solid #eceef0;vertical-align:top}
        th{font-size:.88rem;color:#59636d;background:#fafafa;position:sticky;top:0}.date{white-space:nowrap}.page{max-width:240px}.name{max-width:180px}
        .preview{max-width:420px}.preview-text{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
        .badge{display:inline-block;border:1px solid #cdd2d7;border-radius:999px;padding:2px 8px;font-size:.82rem;text-transform:capitalize;background:#fff}
        .badge.pending{font-weight:700}.details-row td{padding:0;border-bottom:1px solid #e5e7e9}.details{padding:16px 18px 18px;background:#fbfbfc}
        details>summary{cursor:pointer;color:#315c86}.reflection{white-space:pre-wrap;margin:12px 0 16px;padding:12px;background:#fff;border:1px solid #e0e3e6;border-radius:7px}
        dl{display:grid;grid-template-columns:max-content 1fr;gap:5px 14px;margin:0 0 14px}dt{font-weight:700}dd{margin:0;overflow-wrap:anywhere}
        .actions{display:flex;flex-wrap:wrap;gap:8px}.actions form{margin:0}.button{font:inherit;padding:7px 11px;border-radius:6px;border:1px solid #8a939b;background:#fff;cursor:pointer}
        .button.primary{font-weight:700}.button.danger{border-color:#b8a1a1}.empty{padding:30px;background:#fff;border:1px solid #d8dce0;border-radius:10px}
        @media(max-width:700px){main{margin-top:22px}dl{grid-template-columns:1fr;gap:2px}.details{padding:14px}}
        </style></head><body><main>';
        echo '<h1>Reader Reflections Inbox</h1>';
        echo '<p class="muted">Preview-only moderation. Nothing is published automatically.</p>';

        echo '<nav class="toolbar" aria-label="Submission status filters">';
        foreach (['all' => 'All', 'pending' => 'Pending', 'publish' => 'Publish', 'private' => 'Private'] as $key => $label) {
            $href = self::formsUrl('submissions') . ($key !== 'all' ? '?status=' . rawurlencode($key) : '');
            echo '<a class="filter'.($filter === $key ? ' active' : '').'" href="'.$e($href).'">'.$e($label).' <span class="count">'.$e((string)$counts[$key]).'</span></a>';
        }
        echo '</nav>';

        if ($visible === []) {
            echo '<div class="empty">No submissions in this view.</div>';
        } else {
            echo '<div class="table-wrap"><table><thead><tr><th>Received</th><th>Page</th><th>Name</th><th>Reflection</th><th>Status</th><th></th></tr></thead><tbody>';
            foreach ($visible as $r) {
                $fields = is_array($r['fields'] ?? null) ? $r['fields'] : [];
                $id = (string)($r['registration_id'] ?? '');
                $received = (string)($r['submitted_at'] ?? '');
                $pageTitle = (string)($fields['page_title'] ?? '');
                $pageUrl = (string)($fields['page_url'] ?? '');
                $name = (string)($fields['name'] ?? ($r['name'] ?? ''));
                $email = (string)($fields['email'] ?? ($r['email'] ?? ''));
                $reflection = (string)($fields['reflection'] ?? ($fields['message'] ?? ($r['message'] ?? '')));
                $status = self::moderationStatus($r);

                echo '<tr>';
                echo '<td class="date">'.$e($received).'</td>';
                echo '<td class="page">'.($pageTitle !== '' ? $e($pageTitle) : '<span class="muted">—</span>').'</td>';
                echo '<td class="name">'.($name !== '' ? $e($name) : '<span class="muted">—</span>').'</td>';
                echo '<td class="preview"><div class="preview-text">'.($reflection !== '' ? $e($reflection) : '<span class="muted">—</span>').'</div></td>';
                echo '<td><span class="badge '.$e($status).'">'.$e($status).'</span></td>';
                echo '<td><details><summary>Open</summary></details></td>';
                echo '</tr>';

                echo '<tr class="details-row"><td colspan="6"><div class="details">';
                echo '<dl>';
                echo '<dt>Page</dt><dd>'.$e($pageTitle !== '' ? $pageTitle : '—').'</dd>';
                echo '<dt>URL</dt><dd>'.$e($pageUrl !== '' ? $pageUrl : '—').'</dd>';
                echo '<dt>Name</dt><dd>'.$e($name !== '' ? $name : '—').'</dd>';
                echo '<dt>Email</dt><dd>'.$e($email !== '' ? $email : '—').'</dd>';
                echo '<dt>ID</dt><dd>'.$e($id).'</dd>';
                echo '</dl>';
                echo '<div class="reflection">'.$e($reflection !== '' ? $reflection : '—').'</div>';
                echo '<div class="actions">';

                foreach ([['publish','Publish','primary'],['private','Private',''],['pending','Pending','']] as $a) {
                    echo '<form method="post" action="'.$e(self::formsUrl('submissions')).'">';
                    echo '<input type="hidden" name="_csrf" value="'.$e(self::token()).'">';
                    echo '<input type="hidden" name="registration_id" value="'.$e($id).'">';
                    echo '<input type="hidden" name="return_status" value="'.$e($filter).'">';
                    echo '<input type="hidden" name="action" value="'.$e($a[0]).'">';
                    echo '<button class="button '.$e($a[2]).'" type="submit">'.$e($a[1]).'</button></form>';
                }
                echo '<form method="post" action="'.$e(self::formsUrl('submissions')).'" onsubmit="return confirm(\'Delete this submission permanently?\')">';
                echo '<input type="hidden" name="_csrf" value="'.$e(self::token()).'">';
                echo '<input type="hidden" name="registration_id" value="'.$e($id).'">';
                echo '<input type="hidden" name="return_status" value="'.$e($filter).'">';
                echo '<input type="hidden" name="action" value="delete">';
                echo '<button class="button danger" type="submit">Delete</button></form>';

                echo '</div></div></td></tr>';
            }
            echo '</tbody></table></div>';
        }

        echo '<script>
        document.querySelectorAll("tbody tr:not(.details-row) details").forEach(function(d){
          d.addEventListener("toggle",function(){
            var detailRow=d.closest("tr").nextElementSibling;
            if(detailRow && detailRow.classList.contains("details-row")){
              detailRow.style.display=d.open?"table-row":"none";
            }
          });
          var row=d.closest("tr").nextElementSibling;
          if(row && row.classList.contains("details-row")) row.style.display="none";
        });
        </script>';
        echo '</main></body></html>';
        exit;
    }

    private static function moderateLocalSubmission(string $projectRoot, string $registrationId, string $result): void
    {
        $file = self::storageFile($projectRoot);
        $rows = self::readRecords($projectRoot);
        $found = false;
        $updated = [];
        $refreshReaderReflections = false;

        foreach ($rows as $row) {
            if ((string)($row['form'] ?? '') === 'reader-reflection') {
                $refreshReaderReflections = true;
            }
            if ((string)($row['registration_id'] ?? '') !== $registrationId) {
                $updated[] = $row;
                continue;
            }

            $found = true;
            if ($result === 'delete') continue;

            $row['status'] = $result;
            $updated[] = $row;
        }

        if (!$found) throw new RuntimeException('Submission not found.');

        $dir = dirname($file);
        $backup = $dir . DIRECTORY_SEPARATOR . 'submissions.backup-' . date('Ymd-His') . '.ndjson';
        if (is_file($file) && !copy($file, $backup)) {
            throw new RuntimeException('Cannot create submissions backup.');
        }
        @chmod($backup, 0600);

        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        $fh = fopen($tmp, 'wb');
        if ($fh === false) throw new RuntimeException('Cannot create temporary submissions file.');

        try {
            foreach ($updated as $row) {
                $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($line === false || fwrite($fh, $line . "\n") === false) {
                    throw new RuntimeException('Cannot write temporary submissions file.');
                }
            }
        } finally {
            fclose($fh);
        }
        @chmod($tmp, 0600);

        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot replace submissions storage.');
        }
        @chmod($file, 0600);

        if ($refreshReaderReflections) {
            self::writeApprovedReflectionsSnapshot($projectRoot, $updated);
        }
    }

    /**
     * Create a privacy-safe static public snapshot containing published
     * Reader Reflections only. Private NDJSON remains authoritative.
     */
    /**
     * Rebuild the privacy-safe published Reader Reflections snapshot.
     * Intended for local admin/build validation; does not expose private fields.
     */
    public static function rebuildApprovedReflectionsSnapshot(string $projectRoot): array
    {
        $rows = self::readRecords($projectRoot);
        self::writeApprovedReflectionsSnapshot($projectRoot, $rows);

        $resolvedRoot = rtrim($projectRoot, "\\/");
        $probe = $resolvedRoot;
        for ($i = 0; $i < 5; $i++) {
            if (is_file($probe . DIRECTORY_SEPARATOR . 'project.json')) {
                $resolvedRoot = $probe;
                break;
            }
            $parent = dirname($probe);
            if ($parent === $probe) break;
            $probe = $parent;
        }

        $file = $resolvedRoot . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'reader-reflections.json';
        $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;

        return [
            'ok' => is_array($data) && is_array($data['reflections'] ?? null),
            'file' => $file,
            'count' => is_array($data['reflections'] ?? null) ? count($data['reflections']) : 0,
        ];
    }

    private static function writeApprovedReflectionsSnapshot(string $projectRoot, array $rows): void
    {
        $resolvedRoot = rtrim($projectRoot, "\\/");
        $probe = $resolvedRoot;
        for ($i = 0; $i < 5; $i++) {
            if (is_file($probe . DIRECTORY_SEPARATOR . 'project.json')) {
                $resolvedRoot = $probe;
                break;
            }
            $parent = dirname($probe);
            if ($parent === $probe) break;
            $probe = $parent;
        }
        if (!is_file($resolvedRoot . DIRECTORY_SEPARATOR . 'project.json')) {
            throw new RuntimeException('Cannot resolve RP project root for Reader Reflections snapshot.');
        }

        $public = [];
        foreach ($rows as $row) {
            if ((string)($row['form'] ?? '') !== 'reader-reflection') continue;
            if (self::moderationStatus($row) !== 'publish') continue;

            $fields = is_array($row['fields'] ?? null) ? $row['fields'] : [];
            $pageUrl = trim((string)($fields['page_url'] ?? ''));
            $pageTitle = trim((string)($fields['page_title'] ?? ''));
            $name = trim((string)($fields['name'] ?? ($row['name'] ?? '')));
            $reflection = trim((string)($fields['reflection'] ?? ($row['message'] ?? '')));
            if ($pageUrl === '' || $reflection === '') continue;

            $path = parse_url($pageUrl, PHP_URL_PATH);
            if (!is_string($path) || $path === '' || $path[0] !== '/') continue;

            $public[] = [
                'id' => (string)($row['registration_id'] ?? ''),
                'submitted_at' => (string)($row['submitted_at'] ?? ''),
                'page_url' => $path,
                'page_title' => $pageTitle,
                'name' => $name,
                'reflection' => $reflection,
            ];
        }

        usort($public, static fn(array $a, array $b): int =>
            strcmp((string)($a['submitted_at'] ?? ''), (string)($b['submitted_at'] ?? ''))
        );

        $payload = [
            'schema_version' => 1,
            'generated_at' => date(DATE_ATOM),
            'count' => count($public),
            'reflections' => $public,
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new RuntimeException('Cannot encode published Reader Reflections snapshot.');
        $json .= "\n";

        $targets = [
            $resolvedRoot . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'reader-reflections.json',
            $resolvedRoot . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'reader-reflections.json',
        ];
        foreach ($targets as $target) {
            $dir = dirname($target);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create Reader Reflections snapshot directory: ' . $dir);
            }
            $tmp = $target . '.tmp-' . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, $json, LOCK_EX) === false) {
                throw new RuntimeException('Cannot write Reader Reflections public snapshot.');
            }
            if (!rename($tmp, $target)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot replace Reader Reflections public snapshot.');
            }
        }
    }

    public static function admin(array $cfg, string $projectRoot): never
    {
        self::startSession();

        if (!self::adminAuthenticated()) {
            self::exportLogin($cfg);
        }
        self::securityHeaders();

        $rows = self::readRecords($projectRoot);
        $count = count($rows);
        $latest = $count ? (string)($rows[$count-1]['submitted_at'] ?? '') : '';

        self::securityHeaders();
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Robots-Tag: noindex, nofollow');

        echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<title>Registrations</title>';
        echo '<style>
        body{font:16px/1.5 system-ui,-apple-system,Segoe UI,sans-serif;margin:0;background:#f5f6f8;color:#222}
        main{max-width:920px;margin:50px auto;padding:0 20px}
        .card{background:#fff;border:1px solid #ddd;border-radius:10px;padding:28px;box-shadow:0 2px 10px rgba(0,0,0,.05)}
        h1{margin-top:0}.stats{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin:24px 0}
        .stat{padding:18px;background:#f7f8fa;border-radius:8px}.stat strong{display:block;font-size:1.5rem}
        .actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:24px}
        .button{display:inline-block;padding:11px 16px;border-radius:6px;text-decoration:none;font-weight:700;border:1px solid #0b4f8a;background:#0b4f8a;color:#fff}
        .button.secondary{background:#fff;color:#0b4f8a}
        form.filters{display:grid;grid-template-columns:1fr 1fr auto;gap:12px;align-items:end;margin-top:24px}
        label{font-weight:600}input{display:block;width:100%;box-sizing:border-box;padding:9px;margin-top:5px}
        @media(max-width:650px){.stats,form.filters{grid-template-columns:1fr}.actions{flex-direction:column}}
        </style></head><body><main><div class="card">';
        echo '<h1>Registrations</h1>';
        echo '<p>Download the current submissions as a CSV ready for Excel/Access import.</p>';
        echo '<div class="stats">';
        echo '<div class="stat"><span>Submissions</span><strong>'.htmlspecialchars((string)$count,ENT_QUOTES,'UTF-8').'</strong></div>';
        echo '<div class="stat"><span>Latest</span><strong style="font-size:1rem">'.htmlspecialchars($latest!==''?$latest:'—',ENT_QUOTES,'UTF-8').'</strong></div>';
        echo '</div>';

        echo '<div class="actions">';
        echo '<a class="button" href="'.htmlspecialchars(self::formsUrl('export'),ENT_QUOTES,'UTF-8').'">Download CSV</a>';
        echo '<a class="button secondary" href="'.htmlspecialchars(self::formsUrl('logout'),ENT_QUOTES,'UTF-8').'">Log out</a>';
        echo '</div>';

        echo '<form class="filters" action="'.htmlspecialchars(self::formsUrl('export'),ENT_QUOTES,'UTF-8').'" method="get">';
        echo '<label>From<input type="date" name="from"></label>';
        echo '<label>To<input type="date" name="to"></label>';
        echo '<button class="button" type="submit">Download filtered CSV</button>';
        echo '</form>';

        echo '</div></main></body></html>';
        exit;
    }

    public static function logout(): never
    {
        self::startSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $p['path'] ?: '/',
                'domain' => $p['domain'] ?: '',
                'secure' => (bool)$p['secure'],
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
        }
        session_destroy();
        header('Location: '.self::formsUrl('admin'), true, 303);
        exit;
    }

    public static function exportCsv(array $cfg, string $projectRoot): never
    {
        self::startSession();

        if (!self::adminAuthenticated()) {
            header('Location: '.self::formsUrl('admin'), true, 303);
            exit;
        }
        self::securityHeaders();

        $from = self::dateParam((string)($_GET['from'] ?? ''));
        $to   = self::dateParam((string)($_GET['to'] ?? ''));
        $form = trim((string)($_GET['form'] ?? ''));

        $rows = self::readRecords($projectRoot);
        $rows = array_values(array_filter($rows, static function(array $r) use ($from, $to, $form): bool {
            if ($form !== '' && (string)($r['form'] ?? '') !== $form) return false;
            $day = substr((string)($r['submitted_at'] ?? ''), 0, 10);
            if ($from !== '' && $day < $from) return false;
            if ($to !== '' && $day > $to) return false;
            return true;
        }));

        $columns = (array)($cfg['export']['columns'] ?? [
            'schema_version','registration_id','submitted_at','form','course_id','course',
            'course_date','delivery','name','email','company','phone','participants',
            'message','language','privacy','status'
        ]);

        $filename = 'bwp-registrations-' . date('Y-m-d-His') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, private');

        $out = fopen('php://output', 'wb');
        if ($out === false) exit;

        // UTF-8 BOM helps Excel/Access recognise Unicode correctly.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $columns, ';', '"', '');
        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $col) $line[] = self::recordValue($row, (string)$col);
            fputcsv($out, $line, ';', '"', '');
        }
        fclose($out);
        exit;
    }

    public static function exportLogin(array $cfg): never
    {
        self::startSession();

        $passwordHash = trim((string)($cfg['export']['password_hash'] ?? ''));
        if ($passwordHash === '') {
            http_response_code(503);
            echo 'CSV export is not configured.';
            exit;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $password = (string)($_POST['password'] ?? '');
            if (password_verify($password, $passwordHash)) {
                session_regenerate_id(true);
                $_SESSION['bwp_export_authenticated'] = true;
                $_SESSION['bwp_export_authenticated_at'] = time();
                $_SESSION['bwp_export_last_activity'] = time();
                header('Location: '.self::formsUrl('admin'), true, 303);
                exit;
            }
            $error = true;
        } else {
            $error = false;
        }

        self::securityHeaders();
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="nl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<title>BWP CSV export</title><body style="font:16px system-ui;max-width:520px;margin:60px auto;padding:20px">';
        echo '<h1>CSV-export</h1>';
        if ($error) echo '<p style="color:#b00020">Onjuist wachtwoord.</p>';
        echo '<form method="post"><label>Wachtwoord<br><input type="password" name="password" required autocomplete="current-password" style="font:inherit;padding:8px;width:100%;margin:8px 0 16px"></label><button style="font:inherit;padding:8px 14px">Aanmelden</button></form>';
        echo '</body></html>';
        exit;
    }

    private static function makeRecord(string $formName, array $clean): array
    {
        // Keep the authoritative form payload in `fields`, but also mirror each
        // validated scalar field at top level. The mirror preserves compatibility
        // with existing BBB CSV exports without baking BBB-specific field names
        // into the generic forms engine.
        $record = [
            'schema_version' => self::SCHEMA_VERSION,
            'registration_id' => date('YmdHis') . '-' . bin2hex(random_bytes(4)),
            'submitted_at' => date(DATE_ATOM),
            'form' => $formName,
            'status' => 'pending',
            'fields' => $clean,
        ];

        foreach ($clean as $key => $value) {
            if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]+$/', $key)) continue;
            if (array_key_exists($key, $record)) continue;
            if (is_scalar($value) || $value === null) {
                $record[$key] = (string)($value ?? '');
            }
        }

        return $record;
    }

    private static function recordValue(array $record, string $key): string
    {
        $value = $record[$key] ?? null;
        if ((is_scalar($value) || $value === null) && $value !== null) return (string)$value;

        $fields = is_array($record['fields'] ?? null) ? $record['fields'] : [];
        $value = $fields[$key] ?? '';
        return (is_scalar($value) || $value === null) ? (string)($value ?? '') : '';
    }

    private static function notificationBody(array $record): string
    {
        $body = [];
        foreach (['registration_id','submitted_at','form','status'] as $key) {
            $value = self::recordValue($record, $key);
            if ($value === '') continue;
            $body[] = ucfirst(str_replace(['_','-'], ' ', $key)) . ': ' . $value;
        }

        $fields = is_array($record['fields'] ?? null) ? $record['fields'] : [];
        foreach ($fields as $key => $value) {
            if (!is_string($key)) continue;
            if (!(is_scalar($value) || $value === null)) continue;
            $body[] = ucfirst(str_replace(['_','-'], ' ', $key)) . ': ' . (string)($value ?? '');
        }

        return implode("\n", $body);
    }

    private static function storageFile(string $projectRoot): string
    {
        $dir = $projectRoot . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'forms';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create private form storage.');
        }
        $deny = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($deny)) @file_put_contents($deny, "Require all denied\nDeny from all\n");
        return $dir . DIRECTORY_SEPARATOR . 'submissions.ndjson';
    }

    private static function store(string $projectRoot, array $record): void
    {
        $file = self::storageFile($projectRoot);
        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        if (file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Cannot store form submission.');
        }
        @chmod($file, 0600);
    }

    private static function writeMailDiagnostic(string $projectRoot, array $record, array $cfg, bool $mailOk): void
    {
        $dir = $projectRoot . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'forms';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) return;

        $mail = is_array($cfg['mail'] ?? null) ? $cfg['mail'] : [];
        $entry = [
            'at' => date(DATE_ATOM),
            'registration_id' => (string)($record['registration_id'] ?? ''),
            'form' => (string)($record['form'] ?? ''),
            'stored' => true,
            'notification_attempted' => true,
            'transport' => strtolower(trim((string)($mail['transport'] ?? 'mail'))),
            'result' => $mailOk ? 'sent' : 'failed',
            'smtp_host' => trim((string)($mail['host'] ?? '')),
            'smtp_port' => (int)($mail['port'] ?? 0),
            'smtp_security' => strtolower(trim((string)($mail['security'] ?? ''))),
            'diagnostic' => self::$mailDiagnostic,
        ];

        $file = $dir . DIRECTORY_SEPARATOR . 'mail-diagnostics.ndjson';
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        if ($line !== false) {
            @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
            @chmod($file, 0600);
        }
    }

    /**
     * RP GUI local-admin bridge.
     * The GUI runs locally and needs structured data instead of the standalone HTML admin page.
     */
    public static function localAdminRecords(string $projectRoot): array
    {
        return self::readRecords($projectRoot);
    }

    /**
     * RP GUI local-admin moderation bridge.
     * Reuses the same atomic rewrite, backup and public-snapshot logic as the Forms admin page.
     */
    public static function localAdminModerate(string $projectRoot, string $registrationId, string $status): void
    {
        $status = strtolower(trim($status));
        if (!in_array($status, ['pending','publish','private','delete'], true)) {
            throw new InvalidArgumentException('Invalid moderation status.');
        }
        self::moderateLocalSubmission($projectRoot, $registrationId, $status);
    }

    private static function readRecords(string $projectRoot): array
    {
        $file = self::storageFile($projectRoot);
        if (!is_file($file)) return [];
        $rows = [];
        $fh = fopen($file, 'rb');
        if ($fh === false) return [];
        while (($line = fgets($fh)) !== false) {
            $r = json_decode($line, true);
            if (is_array($r)) $rows[] = $r;
        }
        fclose($fh);
        return $rows;
    }

    /**
     * Local/admin SMTP diagnostic using the exact same mail transport as form submissions.
     * Returns only transport diagnostics; credentials and message contents are never returned.
     */
    public static function testNotification(array $cfg): array
    {
        $to = trim((string)($cfg['recipient'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [
                'ok' => false,
                'diagnostic' => [
                    'stage' => 'recipient-invalid',
                    'transport' => strtolower(trim((string)(($cfg['mail']['transport'] ?? 'mail')))),
                ],
            ];
        }

        self::$mailDiagnostic = [];
        $ok = self::sendMessage(
            $cfg,
            $to,
            'TransLucid Web Factory SMTP test',
            "This is a test email from TransLucid Web Factory.\n\nIf you received this message, RP Forms email delivery is working.",
            ''
        );

        return [
            'ok' => $ok,
            'recipient' => $to,
            'diagnostic' => self::$mailDiagnostic,
        ];
    }

    private static function notify(array $cfg, array $def, array $record): bool
    {
        $to = trim((string)($def['recipient'] ?? $cfg['recipient'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;

        $subject = self::head((string)($def['subject'] ?? $cfg['subject'] ?? 'Website form'));
        $course = self::recordValue($record, 'course');
        if ($course !== '') $subject .= ' — ' . self::head($course);

        $replyToValue = self::recordValue($record, 'email');
        $replyTo = filter_var($replyToValue, FILTER_VALIDATE_EMAIL) ? $replyToValue : '';

        return self::sendMessage($cfg, $to, $subject, self::notificationBody($record), $replyTo);
    }

    private static function confirm(array $cfg, array $def, array $record): void
    {
        if (empty($def['confirmation']['enabled'])) return;
        $to = self::recordValue($record, 'email');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return;

        $subject = self::head((string)($def['confirmation']['subject'] ?? 'Bevestiging van uw aanvraag'));
        $template = (string)($def['confirmation']['message'] ?? "Bedankt {name}.\n\nWe hebben uw aanvraag ontvangen.");
        $message = strtr($template, [
            '{name}' => self::recordValue($record, 'name'),
            '{course}' => self::recordValue($record, 'course'),
            '{registration_id}' => self::recordValue($record, 'registration_id'),
        ]);

        self::sendMessage($cfg, $to, $subject, $message, '');
    }

    private static function sendMessage(array $cfg, string $to, string $subject, string $body, string $replyTo=''): bool
    {
        $mail = is_array($cfg['mail'] ?? null) ? $cfg['mail'] : [];
        $transport = strtolower(trim((string)($mail['transport'] ?? 'mail')));
        self::$mailDiagnostic = [
            'stage' => 'transport-selected',
            'transport' => $transport,
        ];

        if ($transport === 'smtp') {
            return self::smtpSend($cfg, $mail, $to, $subject, $body, $replyTo);
        }

        $headers = ['Content-Type: text/plain; charset=UTF-8'];
        $from = trim((string)($cfg['from'] ?? ''));
        if (filter_var($from, FILTER_VALIDATE_EMAIL)) $headers[] = 'From: ' . self::head($from);
        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'Reply-To: ' . self::head($replyTo);
        }
        $ok = @mail($to, $subject, $body, implode("\r\n", $headers));
        self::$mailDiagnostic = [
            'stage' => 'php-mail',
            'transport' => 'mail',
            'success' => $ok,
        ];
        return $ok;
    }

    private static function smtpSend(array $cfg, array $mail, string $to, string $subject, string $body, string $replyTo): bool
    {
        $host = trim((string)($mail['host'] ?? ''));
        $port = (int)($mail['port'] ?? 587);
        $security = strtolower(trim((string)($mail['security'] ?? 'starttls')));
        $username = trim((string)($mail['username'] ?? ''));
        $password = (string)($mail['password'] ?? '');
        $timeout = max(5, min(60, (int)($mail['timeout'] ?? 20)));
        $from = trim((string)($cfg['from'] ?? $username));
        $fromName = trim((string)($mail['from_name'] ?? ''));

        self::$mailDiagnostic = [
            'stage' => 'smtp-config',
            'transport' => 'smtp',
            'host' => $host,
            'port' => $port,
            'security' => $security,
            'username_present' => ($username !== ''),
            'password_present' => ($password !== ''),
            'from_valid' => filter_var($from, FILTER_VALIDATE_EMAIL) !== false,
            'to_valid' => filter_var($to, FILTER_VALIDATE_EMAIL) !== false,
        ];

        if ($host === '' || $port < 1 || $port > 65535 || $username === '' || $password === '') {
            self::$mailDiagnostic['stage'] = 'smtp-config-invalid';
            return false;
        }
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            self::$mailDiagnostic['stage'] = 'smtp-address-invalid';
            return false;
        }
        if (!in_array($security, ['starttls','tls','ssl','none'], true)) {
            self::$mailDiagnostic['stage'] = 'smtp-security-invalid';
            return false;
        }

        $target = ($security === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
        $errno = 0;
        $errstr = '';

        self::$mailDiagnostic['stage'] = 'smtp-connect';
        $fp = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
        if (!is_resource($fp)) {
            self::$mailDiagnostic = [
                'stage' => 'smtp-connect-failed',
                'transport' => 'smtp',
                'host' => $host,
                'port' => $port,
                'security' => $security,
                'socket_errno' => $errno,
                'socket_error' => $errstr,
            ];
            return false;
        }
        stream_set_timeout($fp, $timeout);

        try {
            self::$mailDiagnostic['stage'] = 'smtp-greeting';
            self::smtpExpect($fp, [220]);

            self::$mailDiagnostic['stage'] = 'smtp-ehlo';
            self::smtpCommand($fp, 'EHLO ' . self::smtpClientName(), [250]);

            if ($security === 'starttls' || $security === 'tls') {
                self::$mailDiagnostic['stage'] = 'smtp-starttls';
                self::smtpCommand($fp, 'STARTTLS', [220]);

                self::$mailDiagnostic['stage'] = 'smtp-tls-negotiation';
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    self::$mailDiagnostic['stage'] = 'smtp-tls-negotiation-failed';
                    return false;
                }

                self::$mailDiagnostic['stage'] = 'smtp-ehlo-after-tls';
                self::smtpCommand($fp, 'EHLO ' . self::smtpClientName(), [250]);
            }

            self::$mailDiagnostic['stage'] = 'smtp-auth-login';
            self::smtpCommand($fp, 'AUTH LOGIN', [334]);

            self::$mailDiagnostic['stage'] = 'smtp-auth-username';
            self::smtpCommand($fp, base64_encode($username), [334]);

            self::$mailDiagnostic['stage'] = 'smtp-auth-password';
            self::smtpCommand($fp, base64_encode($password), [235]);

            self::$mailDiagnostic['stage'] = 'smtp-mail-from';
            self::smtpCommand($fp, 'MAIL FROM:<' . $from . '>', [250]);

            self::$mailDiagnostic['stage'] = 'smtp-rcpt-to';
            self::smtpCommand($fp, 'RCPT TO:<' . $to . '>', [250, 251]);

            self::$mailDiagnostic['stage'] = 'smtp-data';
            self::smtpCommand($fp, 'DATA', [354]);

            $message = self::buildSmtpMessage(
                $from,
                $fromName,
                $to,
                $subject,
                $body,
                $replyTo
            );

            self::$mailDiagnostic['stage'] = 'smtp-message-write';
            if (@fwrite($fp, $message . "\r\n.\r\n") === false) {
                throw new RuntimeException('SMTP message write failed.');
            }

            self::$mailDiagnostic['stage'] = 'smtp-message-accepted';
            self::smtpExpect($fp, [250]);
            @fwrite($fp, "QUIT\r\n");

            self::$mailDiagnostic = [
                'stage' => 'smtp-complete',
                'transport' => 'smtp',
                'success' => true,
                'host' => $host,
                'port' => $port,
                'security' => $security,
            ];
            return true;
        } catch (Throwable $e) {
            self::$mailDiagnostic = [
                'stage' => (string)(self::$mailDiagnostic['stage'] ?? 'smtp-exception'),
                'transport' => 'smtp',
                'success' => false,
                'host' => $host,
                'port' => $port,
                'security' => $security,
                'error' => $e->getMessage(),
            ];
            return false;
        } finally {
            @fclose($fp);
        }
    }

    private static function buildSmtpMessage(
        string $from,
        string $fromName,
        string $to,
        string $subject,
        string $body,
        string $replyTo
    ): string {
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . self::smtpClientName() . '>',
            'From: ' . self::mailboxHeader($from, $fromName),
            'To: <' . $to . '>',
            'Subject: ' . self::encodeHeader($subject),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
        ];

        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'Reply-To: <' . $replyTo . '>';
        }

        $body = self::normalizeBody($body);
        $encodedBody = quoted_printable_encode($body);

        $data = implode("\r\n", $headers) . "\r\n\r\n" . $encodedBody;
        $data = preg_replace('/(?m)^\./', '..', $data) ?? $data;

        return $data;
    }

    private static function normalizeBody(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = str_replace("\0", '', $body);
        $body = rtrim($body, "\n");
        return str_replace("\n", "\r\n", $body);
    }

    private static function smtpCommand($fp, string $command, array $expected): void
    {
        if (@fwrite($fp, $command . "\r\n") === false) {
            throw new RuntimeException('SMTP write failed.');
        }
        self::smtpExpect($fp, $expected);
    }

    private static function smtpExpect($fp, array $expected): string
    {
        $response = '';

        while (($line = fgets($fp, 515)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') break;
        }

        if ($response === '') throw new RuntimeException('SMTP connection closed.');

        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $expected, true)) {
            // Server replies are safe to log here: no SMTP command, username or
            // password is included. Keep it bounded and single-line.
            $safe = trim(preg_replace('/\s+/', ' ', $response) ?? '');
            if (strlen($safe) > 500) $safe = substr($safe, 0, 500);
            throw new RuntimeException('SMTP ' . $code . ': ' . $safe);
        }

        return $response;
    }

    private static function smtpClientName(): string
    {
        $host = preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['SERVER_NAME'] ?? ''));
        return $host !== '' ? $host : 'localhost';
    }

    private static function mailboxHeader(string $email, string $name): string
    {
        return $name !== ''
            ? self::encodeHeader($name) . ' <' . $email . '>'
            : '<' . $email . '>';
    }

    private static function encodeHeader(string $value): string
    {
        $value = self::head($value);
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    private static function dateParam(string $v): string
    {
        $v = trim($v);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    }

    private static function path(string $p): string
    {
        $p = trim($p);
        return ($p !== '' && $p[0] === '/' && !str_starts_with($p, '//') && !str_contains($p, "\r") && !str_contains($p, "\n")) ? $p : '/';
    }

    private static function head(string $v): string
    {
        return trim(str_replace(["\r","\n"], ' ', $v));
    }

    private static function wantsJson(): bool
    {
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        return str_contains($accept, 'application/json');
    }

    private static function go(string $p, string $code): never
    {
        if (self::wantsJson()) {
            $ok = in_array($code, ['ok', 'stored'], true);
            $messages = [
                'ok' => 'Thank you. Your submission has been received.',
                'stored' => 'Thank you. Your submission has been received.',
                'method' => 'This form could not be submitted with that request method.',
                'csrf' => 'This form session has expired. Please reload the page and try again.',
                'rate' => 'Please wait a little before sending another submission.',
                'form' => 'This form is not configured.',
                'required' => 'Please fill in all required fields.',
                'email' => 'Please enter a valid email address.',
                'length' => 'One of the submitted fields is too long.',
                'minlength' => 'One of the submitted fields is too short.',
            ];
            $status = match ($code) {
                'csrf' => 403,
                'rate' => 429,
                'form', 'method' => 400,
                'required', 'email', 'length', 'minlength' => 422,
                default => $ok ? 200 : 400,
            };
            http_response_code($status);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store, private');
            header('X-Content-Type-Options: nosniff');
            echo json_encode([
                'ok' => $ok,
                'code' => $code,
                'message' => $messages[$code] ?? ($ok ? 'Thank you. Your submission has been received.' : 'The form could not be submitted.'),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        $sep = str_contains($p, '?') ? '&' : '?';
        header('Location: ' . $p . $sep . 'form=' . rawurlencode($code), true, 303);
        exit;
    }
}
