<?php

declare(strict_types=1);

/*
 * Repairs roles rows whose name and label hold a serialized PHP array (e.g. a:2:{i:0;s:8:"employee";i:1;s:6:"waiter";}),
 * left over from an old schema where a user's roles were one serialized column.
 *
 * TRANSACTION RULE: this function never opens, commits or rolls back a transaction. The caller owns it
 * (the migration script wraps the call; the tests rely on DatabaseTestCase's own transaction).
 */

// A file-local copy of the names Domain\Entities\Role::RESERVED_NAMES held when this migration was written, on
// purpose: a run-once migration must not depend on an entity layer that keeps changing after it runs (the
// constant has since gained names this repair has no reason to treat as roles). Do not point it at the constant.
const SERIALIZED_ROLE_REPAIR_RESERVED_NAMES = ['webmaster', 'employee', 'terminal', 'waiter'];

/**
 * @return array{
 *     rows: list<array{roleId: int, tokens: list<string>, droppedTokens: list<string>, userIds: list<int>, pairsCreated: int}>,
 *     rolesCreated: list<string>,
 *     blockedBySlots: list<int>,
 *     blockedByRoleLoss: list<int>
 * }
 *
 * A token with no role of that name becomes a role only when it is reserved or some user_permissions.allowed_roles
 * value names it; any other token is dropped. Writes only when $apply is true, and writes nothing at all when
 * blockedBySlots or blockedByRoleLoss is non-empty. Deleting a role cascades to its daily_role_slots (scheduling
 * history), and a corrupt row whose every token is dropped but which has users would leave those users with no role
 * at all, so both are blocks for a human to resolve, never warnings.
 * Must be called inside a transaction owned by the caller.
 */
function repair_serialized_roles(PDO $pdo, bool $apply): array
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('repair_serialized_roles() must run inside a transaction opened by the caller.');
    }

    $report = ['rows' => [], 'rolesCreated' => [], 'blockedBySlots' => [], 'blockedByRoleLoss' => []];

    $corrupt = $pdo->query("SELECT id, name FROM roles WHERE name ~ '^a:\\d+:\\{' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    if ($corrupt === []) {
        return $report;
    }

    $corruptIds = array_map(fn(array $r) => (int) $r['id'], $corrupt);
    $in = implode(',', $corruptIds);

    $report['blockedBySlots'] = array_map('intval', $pdo->query(
        "SELECT DISTINCT role_id FROM daily_role_slots WHERE role_id IN ({$in}) ORDER BY role_id"
    )->fetchAll(PDO::FETCH_COLUMN));

    // role name -> id, for every healthy role
    $roleIds = [];
    foreach ($pdo->query("SELECT id, name FROM roles WHERE id NOT IN ({$in})")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $roleIds[$r['name']] = (int) $r['id'];
    }

    $permitted = [];
    foreach ($pdo->query('SELECT allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_COLUMN) as $value) {
        foreach (explode(',', (string) $value) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $permitted[$part] = true;
            }
        }
    }

    $usersOf = $pdo->prepare('SELECT user_id FROM user_roles WHERE role_id = ? ORDER BY user_id');
    $planned = []; // "userId:token" pairs already counted for an earlier corrupt row
    $holds = $pdo->prepare('SELECT 1 FROM user_roles WHERE user_id = ? AND role_id = ?');

    $plan = []; // list of [roleId, kept tokens, userIds]
    foreach ($corrupt as $row) {
        $parsed = @unserialize((string) $row['name'], ['allowed_classes' => false]);
        if (!is_array($parsed)) {
            throw new RuntimeException("Role {$row['id']} looks serialized but does not unserialize to an array.");
        }
        $tokens = [];
        foreach ($parsed as $token) {
            if (!is_string($token) || trim($token) === '') {
                throw new RuntimeException("Role {$row['id']} holds a token that is not a non-empty string.");
            }
            $tokens[trim($token)] = true;
        }
        $tokens = array_map('strval', array_keys($tokens)); // numeric-looking keys come back as int

        $kept = [];
        $dropped = [];
        foreach ($tokens as $token) {
            if (array_key_exists($token, $roleIds)) {
                $kept[] = $token;
            } elseif (in_array($token, SERIALIZED_ROLE_REPAIR_RESERVED_NAMES, true) || isset($permitted[$token])) {
                $roleIds[$token] = null; // to be created; the id arrives when applying
                $report['rolesCreated'][] = $token;
                $kept[] = $token;
            } else {
                $dropped[] = $token;
            }
        }

        $usersOf->execute([(int) $row['id']]);
        $userIds = array_map('intval', $usersOf->fetchAll(PDO::FETCH_COLUMN));

        $pairs = 0;
        foreach ($kept as $token) {
            foreach ($userIds as $userId) {
                if (isset($planned["{$userId}:{$token}"])) {
                    continue;
                }
                $planned["{$userId}:{$token}"] = true;
                if ($roleIds[$token] !== null) {
                    $holds->execute([$userId, $roleIds[$token]]);
                    if ($holds->fetchColumn() !== false) {
                        continue;
                    }
                }
                $pairs++;
            }
        }

        $report['rows'][] = [
            'roleId' => (int) $row['id'],
            'tokens' => $tokens,
            'droppedTokens' => $dropped,
            'userIds' => $userIds,
            'pairsCreated' => $pairs,
        ];
        $plan[] = [$kept, $userIds];
        if ($kept === [] && $userIds !== []) {
            $report['blockedByRoleLoss'][] = (int) $row['id'];
        }
    }

    if (!$apply || $report['blockedBySlots'] !== [] || $report['blockedByRoleLoss'] !== []) {
        return $report;
    }

    $createRole = $pdo->prepare('INSERT INTO roles (name, label) VALUES (?, ?) RETURNING id');
    foreach ($report['rolesCreated'] as $token) {
        $createRole->execute([$token, ucfirst($token)]);
        $roleIds[$token] = (int) $createRole->fetchColumn();
    }

    $addPair = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?) ON CONFLICT DO NOTHING');
    foreach ($plan as [$kept, $userIds]) {
        foreach ($kept as $token) {
            foreach ($userIds as $userId) {
                $addPair->execute([$userId, $roleIds[$token]]);
            }
        }
    }

    // ON DELETE CASCADE removes the corrupt rows' own user_roles pairs.
    $pdo->exec("DELETE FROM roles WHERE id IN ({$in})");

    return $report;
}
