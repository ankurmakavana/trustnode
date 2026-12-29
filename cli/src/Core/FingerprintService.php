<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core;

class FingerprintService
{
    public function generate(NormalizedFinding $dto, int|string|null $assetId = null): string
    {
        $scanner = strtolower($dto->scanner ?? '');

        $port = $dto->port;
        if ($port === null) {
            $proto = strtolower($dto->protocol ?? '');
            if ($proto === 'https' || str_contains($proto, 'ssl') || str_contains($proto, 'tls')) {
                $port = 443;
            } else {
                $port = 80;
            }
        }

        if ($scanner === 'nessus') {
            $input = implode('|', [
                $assetId,
                $dto->scannerPluginId ?? '',
                $port,
                strtolower($dto->protocol ?? ''),
            ]);
        } elseif ($scanner === 'nmap') {
            $input = implode('|', [
                $assetId,
                $dto->scannerRuleId ?? $dto->title,
                $port,
            ]);
        } elseif ($scanner === 'burp' || $scanner === 'burpsuite') {
            $input = implode('|', [
                $dto->host ?? $dto->assetIdentifier ?? '',
                $dto->path ?? '',
                $dto->scannerRuleId ?? $dto->title,
                $dto->parameter ?? '',
            ]);
        } elseif ($scanner === 'greenbone' || $scanner === 'openvas') {
            $input = implode('|', [
                $assetId,
                $dto->scannerOid ?? '',
                $port,
            ]);
        } elseif ($scanner === 'repositoryscanner') {
            $input = implode('|', [
                $assetId,
                $dto->scannerRuleId ?? $dto->title,
                $dto->path ?? '',
            ]);
        } elseif ($scanner === 'scascanner') {
            $input = implode('|', [
                $assetId,
                $dto->cve ?? $dto->scannerRuleId ?? $dto->title,
                $dto->path ?? '',
                $dto->parameter ?? '',
            ]);
        } else {
            $input = implode('|', [
                $assetId,
                $dto->title,
                $port,
                $dto->url ?? '',
            ]);
        }

        return hash('sha256', $input);
    }
}
