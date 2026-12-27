<?php

namespace App\Translation;

use Illuminate\Contracts\Translation\Loader;

// Renames words in the JSON catalogue before placeholders are filled, so names such as "Concert Band" keep their wording.
class TerminologyLoader implements Loader
{
    public function __construct(private readonly Loader $loader) {}

    public function load($locale, $group, $namespace = null): array
    {
        $lines = $this->loader->load($locale, $group, $namespace);

        if ($group !== '*' || $namespace !== '*') {
            return $lines;
        }

        $terminology = config('app.readererer_terminology');

        return array_map(fn ($line) => apply_terminology($line, $terminology), $lines);
    }

    public function addNamespace($namespace, $hint): void
    {
        $this->loader->addNamespace($namespace, $hint);
    }

    public function addJsonPath($path): void
    {
        $this->loader->addJsonPath($path);
    }

    public function namespaces(): array
    {
        return $this->loader->namespaces();
    }
}
