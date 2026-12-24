<?php declare(strict_types=1);

use Rector\Config\RectorConfig;
use RectorLaravel\Rector\Class_\DescriptionPropertyToDescriptionAttributeRector;
use RectorLaravel\Rector\Class_\SignaturePropertyToSignatureAttributeRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\AddSeeTestAnnotationRector;

return RectorConfig::configure()
    ->withCache(cacheDirectory: __DIR__ . '/.cache/rector', containerCacheDirectory: __DIR__ . '/vendor')
    ->withSkipPath(__DIR__ . '/tests/Fixtures')
    ->withSkip([
        ReadOnlyPropertyRector::class,
        AddSeeTestAnnotationRector::class,
        // the console attributes exist from Laravel 13 on, and Laravel 12 is supported
        SignaturePropertyToSignatureAttributeRector::class,
        DescriptionPropertyToDescriptionAttributeRector::class,
    ])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        phpunitCodeQuality: true,
        phpunitNarrowAsserts: true,
        phpunitMockToStub: true,
        rectorPreset: true,
    )
    ->withComposerBased()
    ->withPhpSets();
