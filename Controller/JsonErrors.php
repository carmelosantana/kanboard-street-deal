<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Controller;

use InvalidArgumentException;
use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Model\AuditLog;
use Kanboard\Plugin\StreetDeal\Model\RunRejected;

trait JsonErrors
{
    private function rejected(RunRejected $error, string $route, mixed $run = null): void
    {
        $code = $error->getMessage();
        [$status, $message] = match ($code) {
            'bad_request' => [400, 'Invalid request.'],
            'forbidden' => [403, 'Access forbidden.'],
            'not_found' => [404, 'Run not found.'],
            'conflict' => [409, 'Run state has changed.'],
            'rate_limited' => [429, 'Too many requests.'],
            default => throw $error,
        };
        (new AuditLog($this->container))->failure($code, $route, $run);
        $this->response->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function userId(): int
    {
        $userId = $this->userSession->getId();
        if ($userId <= 0) {
            throw new RunRejected('forbidden');
        }
        return $userId;
    }

    private function difficulty(mixed $value): string
    {
        if (!is_string($value)) {
            throw new RunRejected('bad_request');
        }

        try {
            return Difficulty::get($value)->id;
        } catch (InvalidArgumentException $e) {
            throw new RunRejected('bad_request', previous: $e);
        }
    }
}
