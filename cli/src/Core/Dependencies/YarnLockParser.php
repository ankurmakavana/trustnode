<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Dependencies;

class YarnLockParser
{
    public function parse(string $content): array
    {
        if (str_contains($content, '__metadata:')) {
            return [];
        }

        $dependencies = [];
        $seen = [];

        $pattern = '/^"?((?:@[^\/]+\/)?[^@\n"]+)@[^:\n]+:\r?\n\s+version\s+"([^"]+)"/m';

        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $package = trim($match[1], '"');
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
