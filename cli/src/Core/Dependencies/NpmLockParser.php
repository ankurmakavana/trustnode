<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Dependencies;

class NpmLockParser
{
    public function parse(string $jsonContent): array
    {
        $dependencies = [];
        $decoded = json_decode($jsonContent, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return [];
        }

        $lockfileVersion = $decoded['lockfileVersion'] ?? 1;

        if ($lockfileVersion >= 2 && isset($decoded['packages']) && is_array($decoded['packages'])) {
            foreach ($decoded['packages'] as $path => $pkg) {
                if (empty($path)) {
                    continue;
                }

                $name = $pkg['name'] ?? null;
                if (!$name) {
                    $parts = explode('node_modules/', $path);
                    $name = end($parts);
                }

                if (!empty($name) && !empty($pkg['version'])) {
                    $key = $name . '@' . $pkg['version'];
                    $dependencies[$key] = [
                        'ecosystem' => 'npm',
                        'package' => $name,
                        'version' => $pkg['version'],
                    ];
                }
            }
        } elseif (isset($decoded['dependencies']) && is_array($decoded['dependencies'])) {
            $this->parseV1Dependencies($decoded['dependencies'], $dependencies);
        }

        return array_values($dependencies);
    }

    protected function parseV1Dependencies(array $deps, array &$dependencies): void
    {
        foreach ($deps as $name => $pkg) {
            if (!empty($pkg['version'])) {
                $key = $name . '@' . $pkg['version'];
                $dependencies[$key] = [
                    'ecosystem' => 'npm',
                    'package' => $name,
                    'version' => $pkg['version'],
                ];
            }

            if (isset($pkg['dependencies']) && is_array($pkg['dependencies'])) {
                $this->parseV1Dependencies($pkg['dependencies'], $dependencies);
            }
        }
    }
}
