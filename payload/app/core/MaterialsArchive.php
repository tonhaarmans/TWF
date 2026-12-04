<?php
declare(strict_types=1);
final class MaterialsArchive {
    public static function ensure(string $project): string {
        $dir=$project.'/@materials';
        if(is_link($dir)||(!is_dir($dir)&&!@mkdir($dir,0775)&&!is_dir($dir)))throw new RuntimeException('Cannot create local materials archive.');
        return $dir;
    }
    public static function preserve(string $project,string $relative,string $raw): string {
        $dir=self::ensure($project);
        $parts=explode('/',str_replace('\\','/',$relative));
        foreach($parts as $part)if($part===''||$part==='.'||$part==='..'||preg_match('/[\x00-\x1f:*?<>|]/',$part))throw new RuntimeException('Invalid materials filename.');
        $name=array_pop($parts);
        $parts[]=hash('sha256',$raw);
        foreach($parts as $part){$dir.='/'.$part;if(is_link($dir)||(!is_dir($dir)&&!@mkdir($dir,0775)&&!is_dir($dir)))throw new RuntimeException('Cannot create materials folder.');}
        $file=$dir.'/'.$name;
        if(is_link($file))throw new RuntimeException('Linked materials are not allowed.');
        if(is_file($file)){if(hash_file('sha256',$file)!==hash('sha256',$raw))throw new RuntimeException('Existing archive file differs; original not overwritten.');return $file;}
        $handle=@fopen($file,'xb');if(!$handle)throw new RuntimeException('Cannot preserve original material.');
        try{$ok=fwrite($handle,$raw)===strlen($raw)&&fflush($handle);}finally{fclose($handle);}
        if(!$ok){@unlink($file);throw new RuntimeException('Cannot preserve complete original material.');}
        return $file;
    }
    public static function preserveFile(string $project,string $relative,string $file): string {
        if(is_link($file)||!is_file($file))throw new RuntimeException('Cannot read original material.');
        $raw=file_get_contents($file);if($raw===false)throw new RuntimeException('Cannot read original material.');
        return self::preserve($project,$relative,$raw);
    }
}
