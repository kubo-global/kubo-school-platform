<?php

namespace App\Bextrust;

use RuntimeException;

/**
 * A refusal in the Bextrust Action Protocol: the problem name, the HTTP status and
 * the exit code it carries, and a detail for the person who reads it.
 */
class Problem extends RuntimeException
{
    public const STATUS = [
        'unknown-kind' => 404, 'invalid-input' => 400, 'refused' => 422,
        'tampered' => 422, 'changed' => 422, 'not-allowed' => 403,
    ];

    public function __construct(public readonly string $problem, public readonly string $title, public readonly string $detail = '', public readonly string $rule = '')
    {
        parent::__construct($title);
    }

    public function exitCode(): int
    {
        return in_array($this->problem, ['unknown-kind', 'invalid-input'], true) ? 2 : 1;
    }

    public function toArray(): array
    {
        return array_filter([
            'status' => self::STATUS[$this->problem] ?? 422,
            'problem' => $this->problem,
            'rule' => $this->rule,
            'title' => $this->title,
            'detail' => $this->detail,
        ], fn ($v) => $v !== '');
    }
}
