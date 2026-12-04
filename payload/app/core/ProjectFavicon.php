<?php
declare(strict_types=1);
final class ProjectFavicon {
    public static function files(string $engine, string $project): array {
        $config=json_decode((string)@file_get_contents($project.'/project.json'),true) ?: [];
        $choice=(string)($config['favicon']??'tlf');
        if($choice==='tlf')return ['png'=>$engine.'/app/assets/tlf-favicon.png','ico'=>$engine.'/app/assets/tlf-favicon.ico'];
        if($choice==='custom'){
            $files=['png'=>$project.'/images/favicon/icon.png','ico'=>$project.'/images/favicon/icon.ico'];
            foreach($files as $file)if(!is_file($file))throw new RuntimeException('Project favicon is missing. Save your favicon again in Project workspace.');
            return $files;
        }
        return [];
    }
}
