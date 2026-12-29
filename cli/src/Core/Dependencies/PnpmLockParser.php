<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Dependencies;

class PnpmLockParser
{
    public function parse(string $content): array
    {
        $dependencies = [];
        $seen = [];

        $pattern = '/^  \'?\/?((?:@[^\/]+\/)?[^@\/\n\']+)[@\/]([0-9]+\.[0-9]+\.[0-9]+(?:-[a-zA-Z0-9.-]+)?(?:\+[a-zA-Z0-9.-]+)?)(?:\([^\)]+\))?\'?:/m';

        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $package = trim($match[1], "'\"");
                $version = trim($match[2]);

                $key = $package . '@' . $version;
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $dependencies[] = [
                        'ecosystem' => 'npm',
                        'package' => $package,
                        'version' => $version,
                    ];
                }
            }
        }

        return $dependencies;
    }
}
