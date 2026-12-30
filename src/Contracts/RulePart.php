<?php

namespace DreamFactory\Core\System\Contracts;

/**
 * What another package adds to the rules of a server: Data Masking says which values a role gets.
 *
 * A package tags its class in the container with TAG; Components\RuleParts finds it. Ask offers() before anything
 * else: a package may be installed and offer only some of this, or nothing with the licence of the server.
 *
 * $roles maps the `ref` of a role in a draft to its id, or to null while it is not made yet.
 *
 * A part may have `locked(\Closure $do): array` as well: a draft with data in it runs within it, transaction included,
 * so that nobody else changes at the same time what the part keeps.
 */
interface RulePart
{
    const TAG = 'df.rule_part';

    /** check() and apply() */
    const DRAFT = 'draft';
    /** forKey() */
    const KEY = 'key';
    /** export() and compare() */
    const FILE = 'file';

    /** The name of the part in drafts and files: "data". */
    public function name(): string;

    /** @param string $what DRAFT, KEY or FILE */
    public function offers(string $what): bool;

    /** What a draft would mean for this part. Writes nothing. */
    public function check(array $draft, array $roles): array;

    /**
     * Puts this part of a draft into effect. Runs inside the transaction of the draft; to stop it, throw.
     *
     * @return \Closure|null to run after the commit
     */
    public function apply(array $draft, array $roles): ?\Closure;

    /**
     * What somebody who gets a key of this role has to know about the columns of some tables.
     *
     * @param list<array{service_id: int, service: string, table: string}> $tables
     *
     * @return list<array{covered: list<string>, waiting: list<string>, held: list<string>}> by the keys of $tables
     */
    public function forKey(int $roleId, array $tables): array;

    /** This part of the configuration file, by names and sorted. */
    public function export(): array;

    /**
     * What differs between this part of a file and this server.
     *
     * @return list<array{part: string, name: string, what: string, file: ?string, here: ?string, kind: string}>
     */
    public function compare(array $part): array;
}
