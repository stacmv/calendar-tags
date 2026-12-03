<?php
/**
 * Persistence of resolved rule anchors (see SlotDays).
 */
interface AnchorStore
{
    public function get(string $key): ?string;

    public function set(string $key, string $date): void;
}
