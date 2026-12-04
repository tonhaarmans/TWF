<?php declare(strict_types=1);
return ['id'=>'shop','name'=>'Shop','description'=>'A reusable storefront for digital downloads and physical products with search, sorting and external checkout.','author'=>'TransLucid Web Factory','version'=>'0.4.1','engine'=>'2','project_specific'=>false,
 'templates'=>['home'=>__DIR__.'/templates/home.php','page'=>__DIR__.'/templates/page.php','product'=>__DIR__.'/templates/page.php','category'=>__DIR__.'/templates/page.php','product-list'=>__DIR__.'/templates/page.php','shop-home'=>__DIR__.'/templates/home.php'],
 'assets'=>['css'=>['css/site.css'],'js'=>['js/site.js']],
 'capabilities'=>['shop'=>true,'home'=>true,'page'=>true,'responsive'=>true,'rtl'=>true,'accessibility'=>true,'print'=>true], 'settings'=>[]];
