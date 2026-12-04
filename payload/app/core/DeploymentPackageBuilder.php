<?php
declare(strict_types=1);

/**
 * Rhizome Publisher — Hosting-independent deployment package builder.
 *
 * Turns a verified local staging release into a self-contained manual upload
 * package. Rhizome Publisher never connects to FTP/SFTP/FTPS and never stores credentials.
 */
require_once __DIR__.'/WebsiteWorkspace.php';

final class DeploymentPackageBuilder
{
    public const SCHEMA = '1.4';

    /** @return array<string,mixed> */
    public static function build(string $projectRoot, string $projectId, bool $formsEnabled, string $baseUrl = '', array $deployment = []): array
    {
        $projectRoot = rtrim($projectRoot, "\\/");
        if(WebsiteWorkspace::capture($projectRoot)) throw new RuntimeException('Website changes require a new Build and validation before packaging.');
        $baseUrl = rtrim(trim($baseUrl), '/');
        if ($baseUrl === '') {
            throw new RuntimeException('Deployment package blocked: base_url is empty. Set the final public HTTPS URL, rebuild, and stage again.');
        }
        if (!preg_match('~^https://[^/]+(?:/.*)?$~i', $baseUrl)) {
            throw new RuntimeException('Deployment package blocked: base_url must be the final public HTTPS URL.');
        }
        $stagingRoot = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'deployment' . DIRECTORY_SEPARATOR . 'staging';
        $source = $stagingRoot . DIRECTORY_SEPARATOR . 'current';
        $stagingMetaFile = $stagingRoot . DIRECTORY_SEPARATOR . 'current.json';
        if (!is_dir($source)) throw new RuntimeException('No verified staging release exists. Run Stage Deployment first.');

        WebsiteWorkspace::assertPublicExclusions($projectRoot,$source.'/public');
        $errors = DeploymentBoundary::validate($source, $formsEnabled);
        if ($errors) throw new RuntimeException("Staging release failed boundary validation:\n- " . implode("\n- ", $errors));

        $sourceInventory = StagingDeployment::inventory($source);
        $sourceHash = self::inventoryHash($sourceInventory);
        $stagingMeta = self::readJson($stagingMetaFile);
        if (($stagingMeta['verified'] ?? false) !== true || ($stagingMeta['boundary_validated'] ?? false) !== true) {
            throw new RuntimeException('Staging metadata does not mark the current release as verified and boundary validated.');
        }
        if (!empty($stagingMeta['inventory_sha256']) && !hash_equals((string)$stagingMeta['inventory_sha256'], $sourceHash)) {
            throw new RuntimeException('Staging metadata hash does not match the current staging release. Re-stage before packaging.');
        }

        $releaseId = trim((string)($stagingMeta['release_id'] ?? ''));
        if ($releaseId === '') $releaseId = gmdate('Ymd-His') . '-' . substr($sourceHash, 0, 12);
        $safeReleaseId = preg_replace('/[^A-Za-z0-9._-]+/', '-', $releaseId) ?: ('release-' . substr($sourceHash, 0, 12));

        $packagesRoot = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'deployment' . DIRECTORY_SEPARATOR . 'packages';
        self::mkdir($packagesRoot);
        $packageRoot = $packagesRoot . DIRECTORY_SEPARATOR . $safeReleaseId;
        $tmp = $packagesRoot . DIRECTORY_SEPARATOR . '.package-' . $safeReleaseId . '-' . self::randomId();
        if (is_dir($packageRoot)) throw new RuntimeException('Deployment package already exists for release: ' . $safeReleaseId);
        self::mkdir($tmp);

        try {
            $publicTarget = $tmp . DIRECTORY_SEPARATOR . 'UPLOAD-PUBLIC-CONTENTS';
            $privateTarget = $tmp . DIRECTORY_SEPARATOR . 'UPLOAD-PRIVATE-OUTSIDE-WEBROOT';
            self::copyTree($source . DIRECTORY_SEPARATOR . 'public', $publicTarget);
            self::copyTree($source . DIRECTORY_SEPARATOR . 'private', $privateTarget);

            $publicInventory = StagingDeployment::inventory($publicTarget);
            $privateInventory = StagingDeployment::inventory($privateTarget);
            $expectedPublic = self::inventoryForSubtree($sourceInventory, 'public/');
            $expectedPrivate = self::inventoryForSubtree($sourceInventory, 'private/');
            if ($publicInventory !== $expectedPublic) throw new RuntimeException('Public package copy verification failed.');
            if ($privateInventory !== $expectedPrivate) throw new RuntimeException('Private package copy verification failed.');

            $checksums = [];
            foreach ($publicInventory as $rel => $row) $checksums['UPLOAD-PUBLIC-CONTENTS/' . $rel] = $row;
            foreach ($privateInventory as $rel => $row) $checksums['UPLOAD-PRIVATE-OUTSIDE-WEBROOT/' . $rel] = $row;
            ksort($checksums, SORT_STRING);

            $deploymentSnapshot = self::deploymentSnapshot($projectId, $baseUrl, $formsEnabled, $deployment);

            $manifest = [
                'rp_deployment_package_schema' => self::SCHEMA,
                'project_id' => $projectId,
                'release_id' => $safeReleaseId,
                'created_at' => gmdate(DATE_ATOM),
                'source' => 'storage/deployment/staging/current',
                'source_inventory_sha256' => $sourceHash,
                'boundary_validated' => true,
                'staging_verified' => true,
                'hosting_independent' => true,
                'transport' => 'manual FTP/SFTP/FTPS or hosting file manager',
                'credentials_stored_by_rp' => false,
                'manual_production_deployment' => true,
                'base_url' => $baseUrl,
                'forms_runtime' => $formsEnabled,
                'deployment_snapshot' => $deploymentSnapshot,
                'public' => [
                    'directory' => 'UPLOAD-PUBLIC-CONTENTS',
                    'instruction' => 'Upload the CONTENTS of this directory to the website document root.',
                    'files' => count($publicInventory),
                    'bytes' => array_sum(array_column($publicInventory, 'bytes')),
                ],
                'private' => [
                    'directory' => 'UPLOAD-PRIVATE-OUTSIDE-WEBROOT',
                    'required' => $formsEnabled,
                    'instruction' => $formsEnabled
                        ? 'Choose a private deployment root outside the public document root, create its private/ directory, upload these contents there, then point public/_bwp/forms/runtime-path.php (or RP_FORMS_DEPLOY_ROOT) at that deployment root.'
                        : 'No private runtime is required for this release.',
                    'files' => count($privateInventory),
                    'bytes' => array_sum(array_column($privateInventory, 'bytes')),
                ],
            ];
            self::write($tmp . DIRECTORY_SEPARATOR . 'deployment-snapshot.json', json_encode($deploymentSnapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
            self::write($tmp . DIRECTORY_SEPARATOR . 'release-manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
            self::write($tmp . DIRECTORY_SEPARATOR . 'SHA256SUMS.txt', self::checksumText($checksums));
            self::write($tmp . DIRECTORY_SEPARATOR . 'README-FIRST.txt', self::readme($projectId, $safeReleaseId, $formsEnabled, $baseUrl, $deploymentSnapshot));
            self::write($tmp . DIRECTORY_SEPARATOR . 'PRE-UPLOAD-CHECKLIST.txt', self::preUploadChecklist($projectId, $safeReleaseId, $formsEnabled, $baseUrl, $deploymentSnapshot));
            self::write($tmp . DIRECTORY_SEPARATOR . 'UPLOAD-MAP.txt', self::uploadMap($projectId, $formsEnabled, $deploymentSnapshot));
            self::write($tmp . DIRECTORY_SEPARATOR . 'POST-UPLOAD-CHECKLIST.txt', self::postUploadChecklist($projectId, $baseUrl, $formsEnabled));
            self::write($tmp . DIRECTORY_SEPARATOR . 'DEPLOYMENT-RUNBOOK.txt', self::deploymentRunbook($projectId, $safeReleaseId, $baseUrl, $formsEnabled, $deploymentSnapshot));
            self::write($tmp . DIRECTORY_SEPARATOR . 'VERIFICATION-RECORD.txt', self::verificationRecord($projectId, $safeReleaseId, $baseUrl, $formsEnabled));

            if (!@rename($tmp, $packageRoot)) throw new RuntimeException('Could not activate completed deployment package.');
            WebsiteWorkspace::recordPackage($projectRoot,$packageRoot);
            return $manifest + ['path' => $packageRoot, 'zip_name' => 'RP-Deployment-' . $projectId . '-' . $safeReleaseId . '.zip'];
        } catch (Throwable $e) {
            if (is_dir($tmp)) self::deleteTree($tmp);
            throw $e;
        }
    }

    /** @param array<string,array{sha256:string,bytes:int}> $inventory @return array<string,array{sha256:string,bytes:int}> */
    private static function inventoryForSubtree(array $inventory, string $prefix): array
    {
        $out = [];
        foreach ($inventory as $rel => $row) if (str_starts_with($rel, $prefix)) $out[substr($rel, strlen($prefix))] = $row;
        ksort($out, SORT_STRING);
        return $out;
    }

    /** @param array<string,array{sha256:string,bytes:int}> $inventory */
    private static function inventoryHash(array $inventory): string
    {
        $json = json_encode($inventory, JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new RuntimeException('Could not encode package inventory.');
        return hash('sha256', $json);
    }

    /** @return array<string,mixed> */
    private static function readJson(string $file): array
    {
        if (!is_file($file)) throw new RuntimeException('Missing staging metadata: current.json');
        $raw = file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) throw new RuntimeException('Invalid staging metadata: current.json');
        return $data;
    }

    /** @param array<string,array{sha256:string,bytes:int}> $checksums */
    private static function checksumText(array $checksums): string
    {
        $out = "# Rhizome Publisher deployment package SHA-256 checksums\n# Format: SHA256  relative/path\n";
        foreach ($checksums as $rel => $row) $out .= $row['sha256'] . '  ' . $rel . "\n";
        return $out;
    }

    private static function readme(string $projectId, string $releaseId, bool $formsEnabled, string $baseUrl, array $deployment): string
    {
        $urlLine = $baseUrl !== '' ? "Live URL: {$baseUrl}\r\n" : '';
        $private = $formsEnabled
            ? "2. Choose a PRIVATE DEPLOYMENT ROOT outside the public document root (for example a private server directory dedicated to this site). Create a private/ folder inside it.\r\n"
              . "3. Upload the CONTENTS of UPLOAD-PRIVATE-OUTSIDE-WEBROOT into <PRIVATE DEPLOYMENT ROOT>/private/. Never expose that private/ directory through the website.\r\n"
              . "4. In the uploaded public file _bwp/forms/runtime-path.php, set the return value to the absolute server path of <PRIVATE DEPLOYMENT ROOT>. Advanced hosting setups may instead set the RP_FORMS_DEPLOY_ROOT environment variable and leave runtime-path.php blank.\r\n"
            : "2. This release has no private forms runtime. No private upload is required.\r\n";
        return "TRANSLUCID WEB FACTORY — MANUAL UPLOAD\r\n"
            . "================================\r\n\r\n"
            . "Project: {$projectId}\r\nRelease: {$releaseId}\r\n"
            . $urlLine . "\r\n"
            . "TransLucid Web Factory prepared this package on your computer. Follow these instructions if you want to upload the files yourself.\r\n"
            . "Use any suitable transfer method: FTP, FTPS, SFTP, hosting file manager, rsync, or another tool.\r\n\r\n"
            . "READ THESE FILES BEFORE UPLOADING\r\n"
            . "---------------------------------\r\n"
            . "1. PRE-UPLOAD-CHECKLIST.txt\r\n"
            . "2. UPLOAD-MAP.txt\r\n"
            . "3. POST-UPLOAD-CHECKLIST.txt\r\n4. DEPLOYMENT-RUNBOOK.txt\r\n5. VERIFICATION-RECORD.txt\r\n6. deployment-snapshot.json\r\n\r\n"
            . "UPLOAD\r\n------\r\n"
            . "1. Upload the CONTENTS of UPLOAD-PUBLIC-CONTENTS to the website document root. Do not upload the wrapper folder unless your host is deliberately configured that way.\r\n"
            . $private
            . ($formsEnabled
                ? "5. Do NOT upload README-FIRST.txt, PRE-UPLOAD-CHECKLIST.txt, UPLOAD-MAP.txt, POST-UPLOAD-CHECKLIST.txt, DEPLOYMENT-RUNBOOK.txt, VERIFICATION-RECORD.txt, deployment-snapshot.json, release-manifest.json or SHA256SUMS.txt into the public website. Keep them locally as deployment records.\r\n\r\n"
                : "3. Do NOT upload README-FIRST.txt, PRE-UPLOAD-CHECKLIST.txt, UPLOAD-MAP.txt, POST-UPLOAD-CHECKLIST.txt, DEPLOYMENT-RUNBOOK.txt, VERIFICATION-RECORD.txt, deployment-snapshot.json, release-manifest.json or SHA256SUMS.txt into the public website. Keep them locally as deployment records.\r\n\r\n")
            . "FAIL-SAFE RULE\r\n--------------\r\n"
            . "Before replacing live files, make a complete backup of the CURRENT live public site and any private runtime used by it. If the upload or post-upload checks fail, restore that backup before doing anything else.\r\n\r\n"
            . "PACKAGE SAFETY\r\n--------------\r\n"
            . "- Built only from a verified Rhizome Publisher staging release.\r\n"
            . "- Deployment boundary validated before packaging.\r\n"
            . "- Package copy verified with SHA-256.\r\n"
            . "- ZIP verified file-for-file after creation.\r\n"
            . "- No hosting credentials stored or requested by Rhizome Publisher.\r\n";
    }

    private static function preUploadChecklist(string $projectId, string $releaseId, bool $formsEnabled, string $baseUrl, array $deployment): string
    {
        $url = $baseUrl !== '' ? $baseUrl : '(project live URL not configured)';
        $private = $formsEnabled
            ? "[ ] I chose a PRIVATE DEPLOYMENT ROOT outside the public webroot.\r\n"
              . "[ ] I will upload the private runtime into <PRIVATE DEPLOYMENT ROOT>/private/.\r\n"
              . "[ ] I know whether production will use _bwp/forms/runtime-path.php or RP_FORMS_DEPLOY_ROOT to locate that root.\r\n"
              . "[ ] I have backed up the currently live private runtime as well.\r\n"
            : "[ ] This release does not require a private forms runtime.\r\n";
        return "RHIZOME PUBLISHER PRE-UPLOAD CHECKLIST\r\n"
            . "========================\r\n\r\n"
            . "Project: {$projectId}\r\nRelease: {$releaseId}\r\nLive URL: {$url}\r\n\r\n"
            . "Do not start the upload until every applicable item is checked.\r\n\r\n"
            . "[ ] I am uploading to the intended domain/project.\r\n"
            . "[ ] I know the exact public document-root directory on the server.\r\n"
            . "[ ] I have made a complete backup of the CURRENT live public site.\r\n"
            . $private
            . "[ ] My transfer program is set to preserve filenames and subdirectories.\r\n"
            . "[ ] I will upload the CONTENTS of UPLOAD-PUBLIC-CONTENTS, not the wrapper folder itself.\r\n"
            . "[ ] I will not upload package records (README/checklists/manifest/checksums) into the public webroot.\r\n"
            . "[ ] I know how to restore the previous live backup if verification fails.\r\n";
    }

    private static function uploadMap(string $projectId, bool $formsEnabled, array $deployment): string
    {
        $private = $formsEnabled
            ? "UPLOAD-PRIVATE-OUTSIDE-WEBROOT\\*\r\n"
              . "    -> <PRIVATE DEPLOYMENT ROOT>/private/\r\n"
              . "    -> PRIVATE DEPLOYMENT ROOT must be OUTSIDE the public document root\r\n"
              . "    -> set public/_bwp/forms/runtime-path.php to the absolute PRIVATE DEPLOYMENT ROOT\r\n"
              . "       OR set the RP_FORMS_DEPLOY_ROOT environment variable\r\n"
              . "    -> NEVER expose the private/ directory through the website\r\n"
            : "UPLOAD-PRIVATE-OUTSIDE-WEBROOT\\*\r\n    -> no upload required for this release\r\n";
        return "RHIZOME PUBLISHER UPLOAD MAP\r\n==============\r\n\r\n"
            . "Project: {$projectId}\r\n"
            . self::deploymentText($deployment) . "\r\n"
            . "UPLOAD-PUBLIC-CONTENTS\\*\r\n"
            . "    -> WEBSITE DOCUMENT ROOT\r\n"
            . "    -> upload the CONTENTS, not the wrapper folder\r\n\r\n"
            . $private . "\r\n"
            . "KEEP LOCAL ONLY\r\n"
            . "    README-FIRST.txt\r\n"
            . "    PRE-UPLOAD-CHECKLIST.txt\r\n"
            . "    UPLOAD-MAP.txt\r\n"
            . "    POST-UPLOAD-CHECKLIST.txt\r\n"
            . "    DEPLOYMENT-RUNBOOK.txt\r\n"
            . "    VERIFICATION-RECORD.txt\r\n"
            . "    deployment-snapshot.json\r\n"
            . "    release-manifest.json\r\n"
            . "    SHA256SUMS.txt\r\n\r\n"
            . "Rhizome Publisher does not assume provider directory names. The public handler locates the private runtime through _bwp/forms/runtime-path.php or RP_FORMS_DEPLOY_ROOT; Local Preview continues to use the automatic deploy/private layout.\r\n";
    }

    private static function postUploadChecklist(string $projectId, string $baseUrl, bool $formsEnabled): string
    {
        $url = $baseUrl !== '' ? $baseUrl : '(project live URL not configured)';
        $forms = $formsEnabled
            ? "[ ] _bwp/forms/runtime-path.php or RP_FORMS_DEPLOY_ROOT points to the intended private deployment root.\r\n"
              . "[ ] I tested the production form without using a real client recipient where that would be inappropriate.\r\n"
              . "[ ] Form submission reached the expected thank-you/result page and private runtime is not web-accessible.\r\n"
            : '';
        return "RHIZOME PUBLISHER POST-UPLOAD CHECKLIST\r\n"
            . "=========================\r\n\r\n"
            . "Project: {$projectId}\r\nLive URL: {$url}\r\n\r\n"
            . "[ ] Homepage loads over HTTPS.\r\n"
            . "[ ] Several internal pages load correctly.\r\n"
            . "[ ] CSS, images and other static assets load correctly.\r\n"
            . "[ ] Navigation works.\r\n"
            . "[ ] No Rhizome Publisher authoring/build/storage files are publicly reachable.\r\n"
            . $forms
            . "[ ] Browser developer console shows no obvious production-breaking errors.\r\n"
            . "[ ] If any required check failed, I restored the previous live backup.\r\n"
            . "[ ] If all required checks passed, I kept this deployment package and backup as release records.\r\n";
    }

    private static function deploymentRunbook(string $projectId, string $releaseId, string $baseUrl, bool $formsEnabled, array $deployment): string
    {
        $url = $baseUrl !== '' ? $baseUrl : '(project live URL not configured)';
        $privateStep = $formsEnabled
            ? "5. Choose a PRIVATE DEPLOYMENT ROOT outside the public webroot and create its private/ directory.\r\n"
              . "6. Upload the CONTENTS of UPLOAD-PRIVATE-OUTSIDE-WEBROOT into <PRIVATE DEPLOYMENT ROOT>/private/.\r\n"
              . "7. Set the uploaded public _bwp/forms/runtime-path.php to the absolute PRIVATE DEPLOYMENT ROOT, or configure RP_FORMS_DEPLOY_ROOT in the hosting environment.\r\n"
            : "5. No private runtime upload is required for this release.\r\n";
        return "RHIZOME PUBLISHER PRODUCTION DEPLOYMENT RUNBOOK\r\n"
            . "=================================\r\n\r\n"
            . "Project: {$projectId}\r\nRelease: {$releaseId}\r\nLive URL: {$url}\r\n\r\n"
            . "PURPOSE\r\n-------\r\n"
            . "This runbook is the release-specific production procedure. Rhizome Publisher prepared and verified the package; the human operator controls the hosting account and transfer. Provider information is informational only.\r\n\r\n"
            . "BEFORE CHANGE\r\n-------------\r\n"
            . "1. Confirm project, release and live URL above.\r\n"
            . "2. Complete PRE-UPLOAD-CHECKLIST.txt.\r\n"
            . "3. Back up the CURRENT live public site and, where applicable, its private runtime. Keep that backup untouched until verification passes.\r\n\r\n"
            . "DEPLOY\r\n------\r\n"
            . "4. Upload the CONTENTS of UPLOAD-PUBLIC-CONTENTS to the website document root.\r\n"
            . $privateStep
            . ($formsEnabled
                ? "8. Do not upload Rhizome Publisher package records into the public webroot.\r\n\r\n"
                : "6. Do not upload Rhizome Publisher package records into the public webroot.\r\n\r\n")
            . "VERIFY BEFORE DECLARING SUCCESS\r\n-------------------------------\r\n"
            . ($formsEnabled
                ? "9. Open {$url} over HTTPS and verify the homepage.\r\n"
                  . "10. Verify several internal pages, navigation, CSS, images and other static assets.\r\n"
                  . "11. Confirm Rhizome Publisher authoring/build/storage/package files are not publicly reachable.\r\n"
                  . "12. Submit one safe production form test and confirm the expected result/thank-you page.\r\n"
                  . "13. Confirm the private runtime is not directly web-accessible.\r\n"
                  . "14. Check the browser console for production-breaking errors.\r\n"
                  . "15. Complete POST-UPLOAD-CHECKLIST.txt and record the outcome in VERIFICATION-RECORD.txt.\r\n\r\n"
                : "7. Open {$url} over HTTPS and verify the homepage.\r\n"
                  . "8. Verify several internal pages, navigation, CSS, images and other static assets.\r\n"
                  . "9. Confirm Rhizome Publisher authoring/build/storage/package files are not publicly reachable.\r\n"
                  . "10. Check the browser console for production-breaking errors.\r\n"
                  . "11. Complete POST-UPLOAD-CHECKLIST.txt and record the outcome in VERIFICATION-RECORD.txt.\r\n\r\n")
            . "ROLLBACK RULE\r\n-------------\r\n"
            . "If any required verification fails, STOP. Restore the complete pre-deployment backup of the public site and applicable private runtime. Verify the restored site before investigating the failed release. Do not repair an uncertain live deployment in place.\r\n\r\n"
            . "SUCCESS RULE\r\n------------\r\n"
            . "The deployment is complete only when all required post-upload checks pass. Keep this package, the completed verification record and the pre-deployment backup as release records according to your retention policy.\r\n";
    }

    private static function verificationRecord(string $projectId, string $releaseId, string $baseUrl, bool $formsEnabled): string
    {
        $url = $baseUrl !== '' ? $baseUrl : '(project live URL not configured)';
        $forms = $formsEnabled
            ? "[ ] Production private-runtime path configured\r\n[ ] Production form test passed\r\n[ ] Private runtime not web-accessible\r\n"
            : "[N/A] No private forms runtime in this release\r\n";
        return "RHIZOME PUBLISHER DEPLOYMENT VERIFICATION RECORD\r\n"
            . "==================================\r\n\r\n"
            . "Project: {$projectId}\r\nRelease: {$releaseId}\r\nLive URL: {$url}\r\n\r\n"
            . "Deployment date/time: ______________________________\r\n"
            . "Operator:             ______________________________\r\n"
            . "Backup reference:     ______________________________\r\n\r\n"
            . "[ ] Correct project/domain confirmed\r\n"
            . "[ ] Public upload completed\r\n"
            . ($formsEnabled ? "[ ] Private runtime upload completed\r\n" : "[N/A] Private runtime upload not required\r\n")
            . "[ ] Homepage HTTPS passed\r\n"
            . "[ ] Internal pages/navigation passed\r\n"
            . "[ ] CSS/images/assets passed\r\n"
            . "[ ] No Rhizome Publisher private/build/storage files exposed\r\n"
            . $forms
            . "[ ] Browser console has no production-breaking errors\r\n\r\n"
            . "FINAL OUTCOME (check one)\r\n"
            . "[ ] PASSED - release accepted as production\r\n"
            . "[ ] FAILED - rollback performed\r\n\r\n"
            . "Rollback backup restored:  yes / no / not required\r\n"
            . "Notes:\r\n____________________________________________________________\r\n"
            . "____________________________________________________________\r\n";
    }

    /** @return array<string,mixed> */
    private static function deploymentSnapshot(string $projectId, string $baseUrl, bool $formsEnabled, array $deployment): array
    {
        $hosting = is_array($deployment['hosting'] ?? null) ? $deployment['hosting'] : [];
        // Backward compatibility with 8C.14.7 snapshots/configs that used deployment.provider.
        $provider = trim((string)($hosting['provider'] ?? ($deployment['provider'] ?? '')));
        $publicRole = trim((string)($deployment['public_role'] ?? 'document root')) ?: 'document root';
        $privateRole = trim((string)($deployment['private_role'] ?? 'outside webroot')) ?: 'outside webroot';
        $notes = trim((string)($deployment['notes'] ?? ''));
        return [
            'schema' => '1.1',
            'project_id' => $projectId,
            'live_url' => $baseUrl,
            'manual_transfer' => true,
            'hosting' => [
                'provider' => $provider !== '' ? $provider : null,
                'informational_only' => true,
            ],
            'public_role' => $publicRole,
            'private_role' => $formsEnabled ? $privateRole : null,
            'forms_runtime' => $formsEnabled ? 'enabled' : 'disabled',
            'credentials_included' => false,
            'provider_affects_deployment' => false,
            'notes' => $notes !== '' ? $notes : null,
        ];
    }

    private static function deploymentText(array $d): string
    {
        $out = '';
        if (!empty($d['live_url'])) $out .= "Live URL: {$d['live_url']}\r\n";
        $provider = trim((string)($d['hosting']['provider'] ?? ''));
        if ($provider !== '') $out .= "Hosting note: {$provider} (informational only; does not affect deployment)\r\n";
        $out .= "Public role: {$d['public_role']}\r\n";
        if (!empty($d['private_role'])) $out .= "Private role: {$d['private_role']}\r\n";
        if (!empty($d['notes'])) $out .= "Project deployment note: {$d['notes']}\r\n";
        return $out;
    }

    private static function randomId(): string { try { return bin2hex(random_bytes(4)); } catch (Throwable) { return substr(hash('sha256', uniqid('', true)), 0, 8); } }
    private static function copyTree(string $source, string $target): void
    {
        if (!is_dir($source)) throw new RuntimeException('Package source directory is missing: ' . $source);
        self::mkdir($target);
        $source = rtrim($source, "\\/");
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($source) + 1); $dst = $target . DIRECTORY_SEPARATOR . $rel;
            if ($item->isDir()) self::mkdir($dst); elseif ($item->isFile()) { self::mkdir(dirname($dst)); if (!@copy($item->getPathname(), $dst)) throw new RuntimeException('Could not copy package file: ' . str_replace('\\', '/', $rel)); }
        }
    }
    private static function write(string $file, string $data): void { if (@file_put_contents($file, $data, LOCK_EX) === false) throw new RuntimeException('Could not write package file: ' . $file); }
    private static function deleteTree(string $root): void
    {
        if (!is_dir($root)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        @rmdir($root);
    }
    private static function mkdir(string $dir): void { if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Could not create package directory: ' . $dir); }
}
