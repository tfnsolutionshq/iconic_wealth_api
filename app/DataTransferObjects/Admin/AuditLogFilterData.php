<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Admin;

final readonly class AuditLogFilterData
{
    public function __construct(
        public ?string $type = null,
        public ?string $date = null,
        public ?string $from = null,
        public ?string $to = null,
        public ?string $search = null,
        public int $perPage = 15,
        public int $page = 1,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $type = isset($data['type']) && (string) $data['type'] !== '' && (string) $data['type'] !== 'all'
            ? strtolower((string) $data['type'])
            : null;

        $date = isset($data['date']) && (string) $data['date'] !== '' && (string) $data['date'] !== 'all'
            ? strtolower((string) $data['date'])
            : null;

        $search = isset($data['search']) && trim((string) $data['search']) !== ''
            ? trim((string) $data['search'])
            : null;

        $from = isset($data['from']) && trim((string) $data['from']) !== ''
            ? (string) $data['from']
            : null;

        $to = isset($data['to']) && trim((string) $data['to']) !== ''
            ? (string) $data['to']
            : null;

        $perPage = isset($data['per_page'])
            ? max(1, min(100, (int) $data['per_page']))
            : 15;

        $page = isset($data['page'])
            ? max(1, (int) $data['page'])
            : 1;

        return new self(
            type: $type,
            date: $date,
            from: $from,
            to: $to,
            search: $search,
            perPage: $perPage,
            page: $page,
        );
    }
}

