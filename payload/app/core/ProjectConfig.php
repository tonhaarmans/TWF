<?php
declare(strict_types=1);

require_once __DIR__ . '/TlfPaths.php';

final class ProjectConfig
{
    public static function projectsRoot(string $engineRoot): string
    {
        return TlfPaths::projectsRoot($engineRoot);
    }

    public static function assertId(string $id): void
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $id)) {
            throw new RuntimeException('Invalid project id. Use letters, digits, underscore or hyphen.');
        }
    }


    /** Resolve user-entered project ids case-insensitively to the canonical
     * project directory name. All subsequent BWP operations use that casing. */
    public static function canonicalId(string $engineRoot, string $id): string
    {
        self::assertId($id);
        $dir = self::projectsRoot($engineRoot);
        if (!is_dir($dir)) throw new RuntimeException("Projects directory not found.");
        $matches = [];
        foreach (scandir($dir) ?: [] as $candidate) {
            if ($candidate === '.' || $candidate === '..') continue;
            if (!is_dir($dir . DIRECTORY_SEPARATOR . $candidate)) continue;
            if (strcasecmp($candidate, $id) === 0) $matches[] = $candidate;
        }
        if (count($matches) === 0) throw new RuntimeException("Unknown project '{$id}'.");
        if (count($matches) > 1) throw new RuntimeException("Ambiguous project id '{$id}'. Project directory names must be unique ignoring case.");
        return $matches[0];
    }

    public static function root(string $engineRoot, string $id): string
    {
        self::assertId($id);
        return self::projectsRoot($engineRoot) . DIRECTORY_SEPARATOR . $id;
    }

    public static function load(string $engineRoot, string $id): array
    {
        $id = self::canonicalId($engineRoot, $id);
        $root = self::root($engineRoot, $id);
        $file = $root . DIRECTORY_SEPARATOR . 'project.json';
        if (!is_file($file)) throw new RuntimeException("Project '{$id}' has no project.json.");

        $raw = (string)file_get_contents($file);

        // Accept UTF-8 BOM. Windows/PowerShell editors may save JSON with a
        // BOM, which is valid UTF-8 text but causes json_decode() to fail if
        // the BOM is passed through unchanged.
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $config = json_decode($raw, true);
        if (!is_array($config)) {
            $error = json_last_error_msg();
            throw new RuntimeException("Project '{$id}' has invalid project.json: {$error}");
        }
        if (trim((string)($config['project_id'] ?? '')) !== $id) {
            throw new RuntimeException("Project identity mismatch for '{$id}'.");
        }
        if (trim((string)($config['name'] ?? '')) === '') {
            throw new RuntimeException("Project '{$id}' has no name.");
        }

        self::ensureDirectories($root);
        if (self::workflow($config) === 'editable-site') self::ensureEditableSiteRoot($root);
        return ['root'=>$root, 'config'=>$config, 'site'=>self::siteArray($config)];
    }

    public static function discover(string $engineRoot): array
    {
        $dir = self::projectsRoot($engineRoot);
        if (!is_dir($dir)) return [];
        $out = [];
        foreach (scandir($dir) ?: [] as $id) {
            if ($id === '.' || $id === '..' || !is_dir($dir . DIRECTORY_SEPARATOR . $id)) continue;
            try {
                $p = self::load($engineRoot, $id);
                $out[$id] = [
                    'id'=>$id,
                    'name'=>(string)$p['config']['name'],
                    'theme'=>(string)($p['config']['theme'] ?? 'default'),
                    'project_type'=>(string)($p['config']['project_type'] ?? 'legacy'),
                    'base_url'=>(string)($p['config']['base_url'] ?? ''),
                    'valid'=>true,
                ];
            } catch (Throwable $e) {
                $out[$id] = ['id'=>$id,'name'=>$id,'valid'=>false,'error'=>$e->getMessage()];
            }
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    public static function starterTypes(): array
    {
        return [
            'default' => 'Default Website',
            'business' => 'Business Website',
            'blog' => 'Blog',
            'empty' => 'Empty Project',
        ];
    }

    public static function normalizeStarterType(string $starterType): string
    {
        $starterType = strtolower(trim($starterType));
        if ($starterType === '') $starterType = 'default';
        if (!array_key_exists($starterType, self::starterTypes())) {
            throw new RuntimeException("Unknown starter type: {$starterType}");
        }
        return $starterType;
    }

    public static function create(string $engineRoot, string $id, string $name, string $theme='default', string $baseUrl='', string $workflow='brain-driven', string $starterType='default'): array
    {
        self::assertId($id);
        $name = trim($name);
        if ($name === '') throw new RuntimeException('Project name cannot be empty.');
        $starterType = self::normalizeStarterType($starterType);

        $root = self::root($engineRoot, $id);
        if (file_exists($root)) throw new RuntimeException("Project '{$id}' already exists.");
        if (!@mkdir($root, 0775, true) && !is_dir($root)) throw new RuntimeException('Could not create project folder.');

        self::ensureDirectories($root);

        $templateFile = rtrim($engineRoot, DIRECTORY_SEPARATOR) . '/project-templates/' . $starterType . '/project.json.template';
        if (!is_file($templateFile)) throw new RuntimeException("Starter template '{$starterType}' is incomplete.");
        $config = [];
        if (is_file($templateFile)) {
            $config = json_decode((string)file_get_contents($templateFile), true);
            if (!is_array($config)) $config = [];
        }

        $config = array_replace_recursive([
            'schema_version'=>1,
            'project_type'=>'default',
            'project_id'=>$id,
            'name'=>$name,
            'base_url'=>'',
            'base_path'=>'',
            'theme'=>'default',
            'content_mode'=>'note',
            'social_default_image'=>'',
            'theme_settings'=>[],
            'page_defaults'=>['type'=>'page'],
            'preview'=>['port'=>8787],
            'build'=>['directory'=>'build'],
        ], $config);

        $config['project_id']=$id;
        $config['project_type']=$starterType;
        $config['name']=$name;
        $config['theme']=$theme !== '' ? $theme : 'default';
        $config['base_url']=rtrim(trim($baseUrl), '/');
        $config['workflow']=self::normalizeWorkflow($workflow);

        self::save($engineRoot, $id, $config);

        $templateReadme = rtrim($engineRoot, DIRECTORY_SEPARATOR) . '/project-templates/' . $starterType . '/PROJECT-README.md';
        if (is_file($templateReadme)) @copy($templateReadme, $root . '/PROJECT-README.md');

        return self::load($engineRoot, $id);
    }

    public static function save(string $engineRoot, string $id, array $config): void
    {
        $id = self::canonicalId($engineRoot, $id);
        $root = self::root($engineRoot, $id);
        if (!is_dir($root)) throw new RuntimeException("Project folder does not exist: {$root}");
        $config['project_id']=$id;

        $json = json_encode($config, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if ($json === false) throw new RuntimeException('Could not encode project configuration.');

        $file=$root.'/project.json'; $tmp=$file.'.tmp'; $bak=$file.'.bak';
        if (@file_put_contents($tmp,$json.PHP_EOL,LOCK_EX)===false) throw new RuntimeException('Could not write project.json.tmp.');
        if (is_file($file) && !@copy($file,$bak)) { @unlink($tmp); throw new RuntimeException('Could not back up project.json.'); }
        if (is_file($file) && !@unlink($file)) { @unlink($tmp); throw new RuntimeException('Could not replace project.json.'); }
        if (!@rename($tmp,$file)) {
            if (is_file($bak)) @copy($bak,$file);
            @unlink($tmp);
            throw new RuntimeException('Could not activate project.json.');
        }
    }

    public static function siteArray(array $c): array
    {
        $settings=$c['theme_settings']??[]; if(!is_array($settings))$settings=[];
        $defaults=$c['page_defaults']??['type'=>'page']; if(!is_array($defaults))$defaults=['type'=>'page'];
        $mode=(string)($c['content_mode']??(($c['content_source']??'')==='native'?'graph':'note'));
        return [
            'name'=>(string)($c['site_title'] ?? $c['name'] ?? ''),
            'subtitle'=>(string)($c['site_subtitle'] ?? ''),
            'navigation'=>is_array($c['navigation']??null)?$c['navigation']:[],
            'multilingual'=>is_array($c['multilingual']??null)?$c['multilingual']:[],
            'website_language'=>(string)($c['website_language']??(strcasecmp((string)($c['project_id']??''),'WOW3')===0?'nl':'en')),
            'wow'=>is_array($c['wow']??null)?$c['wow']:[],
            'authored_content'=>is_array($c['authored_content']??null)?$c['authored_content']:[],
            'footer'=>is_array($c['footer'] ?? null) ? $c['footer'] : [],
            'site_search'=>($c['site_search']??false)===true,
            'ai_crawl_policy'=>in_array(($c['ai_crawl_policy']??'open'),['open','balanced','protected'],true)?($c['ai_crawl_policy']??'open'):'open',
            'base_path'=>(string)($c['base_path']??''),
            'base_url'=>(string)($c['base_url']??''),
            'social_default_image'=>(string)($c['social_default_image']??''),
            'content_mode'=>$mode,
            'multilingual_documents'=>is_array($c['multilingual_documents']??null)?$c['multilingual_documents']:[],
            'document_hero'=>is_array($c['document_hero']??null)?$c['document_hero']:[],
            'publishing'=>['theme'=>(string)($c['theme']??'default'),'content_mode'=>$mode],
            'theme_settings'=>$settings,
            'update'=>['web_access'=>'disabled'],
            'page_defaults'=>$defaults,
            'forms'=>is_array($c['forms']??null) ? $c['forms'] : [],
            'machine_readable'=>is_array($c['machine_readable']??null) ? $c['machine_readable'] : [],
            'features'=>is_array($c['features']??null) ? $c['features'] : [],
            'analytics'=>is_array($c['analytics']??null) ? $c['analytics'] : [],
            'build_contract'=>is_array($c['build_contract']??null) ? $c['build_contract'] : [],
            'project'=>[
                'id'=>(string)($c['project_id']??''),
                'schema_version'=>(int)($c['schema_version']??1),
            ],
        ];
    }


    public static function workflow(array $config): string
    {
        $value=trim((string)($config['workflow']??''));
        if($value!=='') return self::normalizeWorkflow($value);
        return (($config['project_id']??'')==='WOW') ? 'editable-site' : 'brain-driven';
    }

    public static function normalizeWorkflow(string $workflow): string
    {
        $workflow=strtolower(trim($workflow));
        if(in_array($workflow,['editable-site','editable','site'],true)) return 'editable-site';
        if(in_array($workflow,['brain-driven','brain','generated'],true)) return 'brain-driven';
        throw new RuntimeException("Unknown project workflow: {$workflow}");
    }

    public static function ensureEditableSiteRoot(string $root): void
    {
        $site=rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'site';
        if(!is_dir($site) && !@mkdir($site,0775,true) && !is_dir($site))
            throw new RuntimeException('Could not create editable site directory.');
    }

    public static function ensureDirectories(string $root): void
    {
        // Do not create brain/raw here: raw means an approved snapshot and is
        // owned exclusively by UpdatePipeline.
        foreach (['brain/export','brain/rejected','brain/graph','data','storage','media','site-assets','images','build'] as $rel) {
            $dir=$root.'/'.str_replace('/',DIRECTORY_SEPARATOR,$rel);
            if (!is_dir($dir) && !@mkdir($dir,0775,true) && !is_dir($dir)) {
                throw new RuntimeException("Could not create project directory: {$rel}");
            }
        }
    }
}
