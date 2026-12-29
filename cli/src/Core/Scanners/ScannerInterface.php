<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Scanners;

use TrustNode\Cli\Core\NormalizedFinding;

interface ScannerInterface
{
    /**
     * @param string[] $lines
     * @return NormalizedFinding[]
     */
    public function scan(string $content, array $lines, string $relativePath, string $repositoryUrl): array;
}
