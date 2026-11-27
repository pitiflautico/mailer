<?php

namespace App\Webmail\Data;

final readonly class FolderInfo
{
    /** @param list<string> $flags */
    public function __construct(
        public string $path,
        public string $name,
        public string $delimiter,
        public ?FolderRole $role,
        public array $flags = [],
    ) {}

    public function selectable(): bool
    {
        return ! in_array('\\noselect', array_map('strtolower', $this->flags), true);
    }
}
