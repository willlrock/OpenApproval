<?php

use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

it('keeps services and policies acyclic and independent of HTTP controllers', function () {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $graph = [];

    foreach (['Services', 'Policies'] as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../app/'.$directory));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Tracker/')) {
                continue;
            }
            $nodes = (new NodeTraverser(new NameResolver))->traverse($parser->parse(file_get_contents($file->getPathname())));
            $dependencies = array_unique(array_map(fn ($name) => $name->toString(), $finder->findInstanceOf($nodes, FullyQualified::class)));
            foreach ($finder->findInstanceOf($nodes, ClassLike::class) as $class) {
                if (! isset($class->namespacedName)) {
                    continue;
                }
                $name = $class->namespacedName->toString();
                foreach ($dependencies as $dependency) {
                    expect(str_starts_with($dependency, 'App\\Http\\Controllers\\'))->toBeFalse($name.' depends on '.$dependency);
                }
                $graph[$name] = array_diff($dependencies, [$name]);
            }
        }
    }

    $visited = [];
    $visit = function (string $name, array $path) use (&$visit, &$visited, $graph): void {
        expect(in_array($name, $path, true))->toBeFalse('Dependency cycle: '.implode(' → ', [...$path, $name]));
        if (isset($visited[$name])) {
            return;
        }
        foreach ($graph[$name] ?? [] as $dependency) {
            if (isset($graph[$dependency])) {
                $visit($dependency, [...$path, $name]);
            }
        }
        $visited[$name] = true;
    };
    expect(count($graph))->toBeGreaterThan(20);
    foreach (array_keys($graph) as $name) {
        $visit($name, []);
    }
});
