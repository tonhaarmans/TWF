<?php
declare(strict_types=1);

require_once __DIR__ . '/BrainGraph.php';
require_once __DIR__ . '/MetadataResolver.php';
require_once __DIR__ . '/BrainRepository.php';
require_once __DIR__ . '/MediaProcessor.php';

/**
 * Safe ingestion boundary for TheBrain exports.
 *
 * brain/export = inbox owned by TheBrain
 * brain/raw    = last approved snapshot used by the website
 * data/        = Publisher status/build metadata
 */
final class UpdatePipeline
{
    private string $exportRoot;
    private string $rawRoot;
    private string $dataRoot;
    private string $storageRoot;
    private string $graphRoot;

    public function __construct(private string $projectRoot, private array $site = [])
    {
        $root = rtrim($projectRoot, DIRECTORY_SEPARATOR);
        $this->exportRoot = $root . '/brain/export';
        $this->rawRoot = $root . '/brain/raw';
        $this->dataRoot = $root . '/data';
        $this->storageRoot = $root . '/storage';
        $this->graphRoot = $root . '/brain/graph';
        $this->ensureDirectory($this->exportRoot);
        $this->ensureDirectory($this->dataRoot);
        $this->ensureDirectory($this->storageRoot);
    }

    public function status(): array
    {
        return [
            'export_ready' => is_file($this->exportRoot . '/thoughts.json') && is_file($this->exportRoot . '/links.json'),
            'raw_ready' => is_file($this->rawRoot . '/thoughts.json') && is_file($this->rawRoot . '/links.json'),
            'last_update' => $this->readStatus()['updated_at'] ?? null,
        ];
    }

    public function run(): array
    {
        $this->ensureDirectory($this->exportRoot);
        $this->ensureDirectory($this->dataRoot);
        $this->ensureDirectory($this->storageRoot);

        $validation = $this->validateExport();
        if (!$validation['ok']) {
            throw new RuntimeException('Export validation failed: ' . implode(' ', $validation['errors']));
        }

        // A Publisher project is bound to one TheBrain Brain. Never allow a
        // technically valid export from another Brain to replace its snapshot.
        $identity = $this->verifyBrainIdentity();
        $changedThoughtIds = $this->changedNoteThoughtIds($this->rawRoot, $this->exportRoot);

        $token = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $stage = $this->storageRoot . '/brain-stage-' . $token;
        $backup = $this->storageRoot . '/brain-backup-' . $token;

        $this->copyTree($this->exportRoot, $stage);

        // Forgotten Thoughts are intentionally outside the active Brain.
        // Strip them, their private folders/attachments and every relationship
        // touching them before the snapshot can become Publisher input.
        $forgotten = $this->removeForgottenThoughts($stage);

        // Validate the sanitized copied snapshot too, so a partial copy can never be activated.
        $this->validateSnapshotOrFail($stage);

        $hadRaw = is_dir($this->rawRoot);
        try {
            if ($hadRaw) {
                if (!@rename($this->rawRoot, $backup)) {
                    $error = error_get_last();
                    $detail = is_array($error) ? trim((string)($error['message'] ?? '')) : '';
                    throw new RuntimeException(
                        "Could not move the current brain/raw snapshot to a temporary backup.\n" .
                        "Source: {$this->rawRoot}\n" .
                        "Target: {$backup}\n" .
                        ($detail !== '' ? "Windows/PHP: {$detail}" : 'Windows/PHP did not provide an additional error message.')
                    );
                }
            }
            if (!@rename($stage, $this->rawRoot)) {
                $error = error_get_last();
                $detail = is_array($error) ? trim((string)($error['message'] ?? '')) : '';
                $rollbackOk = true;
                if ($hadRaw && is_dir($backup)) {
                    $rollbackOk = @rename($backup, $this->rawRoot);
                }
                throw new RuntimeException(
                    "Could not activate the new Brain snapshot.\n" .
                    "Source: {$stage}\n" .
                    "Target: {$this->rawRoot}\n" .
                    ($detail !== '' ? "Windows/PHP: {$detail}\n" : "Windows/PHP did not provide an additional error message.\n") .
                    'Rollback: ' . ($rollbackOk ? 'previous approved snapshot restored.' : 'WARNING: automatic restore failed; backup remains at ' . $backup)
                );
            }
            if (is_dir($backup)) $this->removeTree($backup);
            $graph = BrainGraph::write($this->rawRoot, $this->graphRoot);
            $repo = new BrainRepository($this->projectRoot, $this->site);
            $media = (new MediaProcessor($this->projectRoot))->build($repo);
        } catch (Throwable $e) {
            if (is_dir($stage)) $this->removeTree($stage);
            throw $e;
        }

        $previewPath = '/';
        if ($changedThoughtIds) {
            try {
                $repo = new BrainRepository($this->projectRoot, $this->site);
                foreach (array_reverse($changedThoughtIds) as $changedId) {
                    $changedPage = $repo->pageById($changedId);
                    if ($changedPage) { $previewPath = (string)$changedPage['url']; break; }
                }
            } catch (Throwable) {
                $previewPath = '/';
            }
        }

        $status = [
            'version' => '8C.8.3',
            'updated_at' => date(DATE_ATOM),
            'thoughts' => $validation['thoughts'],
            'links' => $validation['links'],
            'notes' => $validation['notes'],
            'forgotten_excluded' => $forgotten,
            'preview_path' => $previewPath,
            'changed_notes' => count($changedThoughtIds),
            'brain' => $identity,
            'media' => $media,
            'graph' => [
                'schemaVersion' => $graph['schemaVersion'],
                'rootThoughtId' => $graph['rootThoughtId'],
                'thoughts' => $graph['counts']['thoughts'],
                'links' => $graph['counts']['links'],
            ],
        ];
        $json = json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($this->dataRoot . '/publisher-status.json', $json . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Snapshot activated, but Publisher status could not be written.');
        }

        // Only after successful activation: make export a clean TheBrain inbox again.
        $this->emptyDirectory($this->exportRoot);
        return $status;
    }


    /** @return list<string> changed thought ids, oldest to newest */
    private function changedNoteThoughtIds(string $oldRoot, string $newRoot): array
    {
        $ids=[];
        if (!is_dir($newRoot)) return [];
        foreach (new DirectoryIterator($newRoot) as $item) {
            if (!$item->isDir() || $item->isDot()) continue;
            $id=$item->getFilename();
            if (!preg_match('/^[a-f0-9-]{36}$/i',$id)) continue;
            $new=$item->getPathname().'/Notes.md';
            if (!is_file($new)) continue;
            $old=rtrim($oldRoot,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$id.DIRECTORY_SEPARATOR.'Notes.md';
            if (!is_file($old) || hash_file('sha256',$old)!==hash_file('sha256',$new)) {
                $ids[]=['id'=>$id,'mtime'=>(int)(filemtime($new) ?: 0)];
            }
        }
        usort($ids,static fn(array $a,array $b):int=>$a['mtime']<=>$b['mtime']);
        return array_column($ids,'id');
    }

    private function verifyBrainIdentity(): array
    {
        $exportIdentity = $this->readBrainIdentity($this->exportRoot);
        if ($exportIdentity === null) {
            throw new RuntimeException('TheBrain export has no readable BrainId in meta.json. Nothing has been changed.');
        }

        $identityFile = $this->dataRoot . '/brain-identity.json';
        $boundIdentity = $this->readIdentityFile($identityFile);

        // Upgrade existing Publisher projects safely: bind to the already
        // approved snapshot, never silently to whatever happens to be in inbox.
        if ($boundIdentity === null && is_file($this->rawRoot . '/thoughts.json')) {
            $boundIdentity = $this->readBrainIdentity($this->rawRoot);
        }

        if ($boundIdentity !== null && !hash_equals($boundIdentity['brain_id'], $exportIdentity['brain_id'])) {
            $expectedName = $boundIdentity['name'] !== '' ? $boundIdentity['name'] : (string)($this->site['name'] ?? 'this Publisher site');
            $actualName = $exportIdentity['name'] !== '' ? $exportIdentity['name'] : 'another Brain';
            $rejected = $this->rejectCurrentExport($exportIdentity);
            $rejectedMessage = $rejected !== null
                ? " The rejected export was moved to {$rejected}."
                : " The rejected export could not be moved and has been left in brain/export.";
            throw new RuntimeException(
                "Wrong TheBrain export. This Publisher project is linked to '{$expectedName}' " .
                "({$boundIdentity['brain_id']}), but the supplied export belongs to '{$actualName}' " .
                "({$exportIdentity['brain_id']}). The approved site has not been changed." .
                $rejectedMessage
            );
        }

        $identity = $boundIdentity ?? $exportIdentity;
        if ($identity['name'] === '' && $exportIdentity['name'] !== '') {
            $identity['name'] = $exportIdentity['name'];
        }
        $this->writeIdentityFile($identityFile, $identity);
        return $identity;
    }

    private function rejectCurrentExport(array $identity): ?string
    {
        $rejectedRoot = $this->projectRoot . '/brain/rejected';
        $this->ensureDirectory($rejectedRoot);

        $safeId = preg_replace('/[^0-9a-z-]+/i', '-', (string)($identity['brain_id'] ?? 'unknown')) ?: 'unknown';
        $folder = date('Ymd-His') . '-wrong-brain-' . $safeId;
        $target = $rejectedRoot . '/' . $folder;

        try {
            $this->copyTree($this->exportRoot, $target);
            $this->emptyDirectory($this->exportRoot);
            return 'brain/rejected/' . $folder;
        } catch (Throwable $e) {
            if (is_dir($target)) {
                $this->removeTree($target);
            }
            return null;
        }
    }

    private function readBrainIdentity(string $root): ?array
    {
        $meta = $this->readJsonObject($root . '/meta.json');
        $brainId = trim((string)($meta['BrainId'] ?? ''));
        if ($brainId === '') return null;

        $name = '';
        $settingsFile = $root . '/settings.json';
        if (is_file($settingsFile)) {
            $fh = @fopen($settingsFile, 'rb');
            if ($fh) {
                while (($line = fgets($fh)) !== false) {
                    $line = trim(preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line);
                    if ($line === '') continue;
                    $row = json_decode($line, true);
                    if (is_array($row) && (string)($row['BrainId'] ?? '') === $brainId) {
                        $value = trim((string)($row['Value'] ?? ''));
                        if ($value !== '' && !preg_match('/^\d+(?:\.\d+)*$/', $value) && !preg_match('/^[0-9a-f-]{36}$/i', $value)) {
                            $name = $value;
                            break;
                        }
                    }
                }
                fclose($fh);
            }
        }
        return ['brain_id' => $brainId, 'name' => $name];
    }

    private function readIdentityFile(string $file): ?array
    {
        $data = $this->readJsonObject($file);
        $brainId = trim((string)($data['brain_id'] ?? ''));
        if ($brainId === '') return null;
        return ['brain_id' => $brainId, 'name' => trim((string)($data['name'] ?? ''))];
    }

    private function writeIdentityFile(string $file, array $identity): void
    {
        $payload = [
            'brain_id' => (string)$identity['brain_id'],
            'name' => (string)($identity['name'] ?? ''),
            'bound_at' => date(DATE_ATOM),
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($file, $json . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Could not write Publisher Brain identity. Nothing has been changed.');
        }
    }

    private function readJsonObject(string $file): array
    {
        if (!is_file($file)) return [];
        $text = (string)@file_get_contents($file);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $data = json_decode($text, true);
        return is_array($data) ? $data : [];
    }

    /**
     * Remove Forgotten Thoughts from a staged TheBrain snapshot.
     *
     * ForgottenDateTime is TheBrain's explicit marker. We deliberately do not
     * infer "forgotten" from graph position: only TheBrain's own marker counts.
     */
    private function removeForgottenThoughts(string $root): int
    {
        [$thoughts, $thoughtErrors] = $this->readNdjsonStrict($root . '/thoughts.json', 'thoughts.json');
        if ($thoughtErrors) {
            throw new RuntimeException('Cannot filter Forgotten Thoughts: ' . implode(' ', $thoughtErrors));
        }

        $forgotten = [];
        $keptThoughts = [];
        foreach ($thoughts as $thought) {
            $id = trim((string)($thought['Id'] ?? ''));
            $forgottenAt = trim((string)($thought['ForgottenDateTime'] ?? ''));
            if ($id !== '' && $forgottenAt !== '') {
                $forgotten[$id] = true;
                continue;
            }
            $keptThoughts[] = $thought;
        }

        if (!$forgotten) return 0;

        [$links, $linkErrors] = $this->readNdjsonStrict($root . '/links.json', 'links.json');
        if ($linkErrors) {
            throw new RuntimeException('Cannot filter Forgotten Thought links: ' . implode(' ', $linkErrors));
        }
        $keptLinks = array_values(array_filter(
            $links,
            static fn(array $link): bool =>
                !isset($forgotten[(string)($link['ThoughtIdA'] ?? '')]) &&
                !isset($forgotten[(string)($link['ThoughtIdB'] ?? '')])
        ));

        $this->writeNdjson($root . '/thoughts.json', $keptThoughts);
        $this->writeNdjson($root . '/links.json', $keptLinks);

        $attachmentsFile = $root . '/attachments.json';
        if (is_file($attachmentsFile)) {
            [$attachments, $attachmentErrors] = $this->readNdjsonStrict($attachmentsFile, 'attachments.json');
            if ($attachmentErrors) {
                throw new RuntimeException('Cannot filter Forgotten Thought attachments: ' . implode(' ', $attachmentErrors));
            }
            $keptAttachments = array_values(array_filter(
                $attachments,
                static fn(array $attachment): bool =>
                    !isset($forgotten[(string)($attachment['SourceId'] ?? '')])
            ));
            $this->writeNdjson($attachmentsFile, $keptAttachments);
        }

        foreach (array_keys($forgotten) as $id) {
            $dir = $root . DIRECTORY_SEPARATOR . $id;
            if (is_dir($dir)) $this->removeTree($dir);
        }

        return count($forgotten);
    }

    private function writeNdjson(string $file, array $rows): void
    {
        $tmp = $file . '.tmp';
        $fh = @fopen($tmp, 'wb');
        if (!$fh) throw new RuntimeException('Could not write sanitized snapshot: ' . basename($file));

        try {
            foreach ($rows as $row) {
                $json = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($json === false || fwrite($fh, $json . PHP_EOL) === false) {
                    throw new RuntimeException('Could not encode sanitized snapshot: ' . basename($file));
                }
            }
        } finally {
            fclose($fh);
        }

        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Could not activate sanitized snapshot file: ' . basename($file));
        }
    }

    private function validateExport(): array
    {
        $errors = [];
        if (!is_dir($this->exportRoot)) $errors[] = 'brain/export does not exist.';
        if (!is_file($this->exportRoot . '/thoughts.json')) $errors[] = 'thoughts.json is missing.';
        if (!is_file($this->exportRoot . '/links.json')) $errors[] = 'links.json is missing.';
        if ($errors) return ['ok'=>false,'errors'=>$errors,'thoughts'=>0,'links'=>0,'notes'=>0];

        [$thoughts, $thoughtErrors] = $this->readNdjsonStrict($this->exportRoot . '/thoughts.json', 'thoughts.json');
        [$links, $linkErrors] = $this->readNdjsonStrict($this->exportRoot . '/links.json', 'links.json');
        $errors = array_merge($errors, $thoughtErrors, $linkErrors);
        $ids = [];
        foreach ($thoughts as $row) {
            $id = (string)($row['Id'] ?? '');
            if ($id === '') $errors[] = 'A thought has no Id.'; else $ids[$id] = true;
        }
        if (!$thoughts) $errors[] = 'No thoughts found.';

        $notes = 0;
        foreach ($ids as $id => $_) if (is_file($this->exportRoot . '/' . $id . '/Notes.md')) $notes++;
        return ['ok'=>!$errors,'errors'=>$errors,'thoughts'=>count($thoughts),'links'=>count($links),'notes'=>$notes];
    }

    private function validateSnapshotOrFail(string $root): void
    {
        foreach (['thoughts.json','links.json'] as $name) {
            if (!is_file($root . '/' . $name)) throw new RuntimeException("Staged snapshot is missing {$name}.");
            [, $errors] = $this->readNdjsonStrict($root . '/' . $name, $name);
            if ($errors) throw new RuntimeException('Staged snapshot validation failed: ' . implode(' ', $errors));
        }
    }

    private function readNdjsonStrict(string $file, string $label): array
    {
        $rows=[]; $errors=[]; $lineNo=0;
        $fh = @fopen($file, 'rb');
        if (!$fh) return [[], ["Cannot read {$label}."]];
        while (($line = fgets($fh)) !== false) {
            $lineNo++; $line = trim(preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line);
            if ($line === '') continue;
            $row = json_decode($line, true);
            if (!is_array($row)) $errors[] = "{$label}: invalid JSON on line {$lineNo}."; else $rows[]=$row;
        }
        fclose($fh); return [$rows,$errors];
    }

    private function copyTree(string $from, string $to): void
    {
        $this->ensureDirectory($to);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $item) {
            $target = $to . DIRECTORY_SEPARATOR . $it->getSubPathName();
            if ($item->isDir()) $this->ensureDirectory($target);
            elseif (!@copy($item->getPathname(), $target)) throw new RuntimeException('Could not copy export file: ' . $it->getSubPathName());
        }
    }

    private function emptyDirectory(string $dir): void
    {
        if (!is_dir($dir)) { $this->ensureDirectory($dir); return; }
        foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $item) {
            if ($item->isDir() && !$item->isLink()) $this->removeTree($item->getPathname()); else @unlink($item->getPathname());
        }
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        @rmdir($dir);
    }

    private function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Could not create directory: ' . $dir);
    }

    private function readStatus(): array
    {
        $file=$this->dataRoot.'/publisher-status.json';
        if(!is_file($file)) return [];
        $data=json_decode((string)file_get_contents($file),true);
        return is_array($data)?$data:[];
    }
}
