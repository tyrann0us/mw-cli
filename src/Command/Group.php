<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Formatter;
use MwCli\Groups;

/**
 * Lists user groups.
 */
class Group extends Command
{
    private const FIELDS = ['group', 'name', 'members', 'rights'];

    /**
     * Lists the user groups, sorted by internal name, with their members and rights.
     *
     * The group field is the internal name that other commands take; name is the display name
     * in the content language.
     *
     * Rights come from $wgGroupPermissions and $wgGroupInheritsPermissions, minus
     * $wgRevokePermissions. The members field counts the users whose membership hasn't expired.
     * Implicit groups such as * (everyone) and user (every registered user) have no member list,
     * so the field is empty for them. `mw right list <group>` lists one group's rights, one per
     * row.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : List at most this many groups.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: group, name, members, rights.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw group list
     *     mw group list --fields=group,members
     *     mw group list --format=ids
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $groups = new Groups($this->services());
        $members = $groups->members();
        // A wiki has a few dozen groups at most, so they are cut here, not in a query.
        $names = array_slice($groups->names($members), 0, $limit);
        $implicit = $this->services()->getUserGroupManager()->listAllImplicitGroups();

        $language = $this->services()->getContentLanguage();
        $rows = [];
        foreach ($names as $name) {
            $rows[] = [
                'group' => $name,
                // MediaWiki names * through the message group-all.
                'name' => $language->getGroupName($name === '*' ? 'all' : $name),
                'members' => in_array($name, $implicit, true) ? null : (int) ($members[$name] ?? 0),
                'rights' => implode(', ', $groups->rights($name)),
            ];
        }
        Formatter::items($rows, $assocArgs, self::FIELDS, ids: 'group');
    }
}
