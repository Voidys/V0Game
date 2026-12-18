<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\QuickEditorController;
use App\Game\Core\Config\ConfigFieldSchema;
use App\Game\Core\Language;
use App\Game\Core\Player\PlayerRegistration;
use App\Game\Enum\AuthLevel;
use App\Runtime\InstallService;
use App\Tests\Support\GameTestCase;

/**
 * Hardening of the admin tools: renames follow the name rules and uniqueness, the quick editor only reaches players
 * and planets of the emulated universe, source_url is validated as a link, the installer refuses an installed game.
 */
final class AdminNameAndScopeTest extends GameTestCase
{
    private function registration(): PlayerRegistration
    {
        return new PlayerRegistration($this->db, $this->configs, $this->state);
    }

    /**
     * @param array<mixed> $admin
     * @param array<string, mixed> $input
     */
    private function quickEdit(string $edit, int $id, array $input, array $admin): string
    {
        $this->state->USER = $admin;
        $this->state->universeEmulated = 1;
        $this->state->requestPost = $input;
        $this->state->requestInput = ['edit' => $edit, 'id' => $id] + $input;
        $controller = (new QuickEditorController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));

        try {
            return (string) $controller->save()->getContent();
        } catch (\Throwable) {
            // the denial page needs a web session, which a test does not have: the request was refused
            return 'denied';
        }
    }

    public function testUsernameProblem(): void
    {
        [$a] = $this->createPlayer();
        [$b] = $this->createPlayer();
        $reg = $this->registration();

        $this->assertSame('ad_name_invalid', $reg->usernameProblem('bad<name>', 1, (int) $a['id']));
        $this->assertSame('ad_name_exists', $reg->usernameProblem($b['username'], 1, (int) $a['id']));
        $this->assertNull($reg->usernameProblem($a['username'], 1, (int) $a['id']));
        $this->assertNull($reg->usernameProblem('Free Name', 1, (int) $a['id']));
        // the same name in another universe is fine
        $this->assertNull($reg->usernameProblem($b['username'], 2, (int) $a['id']));
    }

    public function testQuickEditorRenameRejectsDuplicateAndInvalid(): void
    {
        [$admin] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        [$user] = $this->createPlayer();
        [$other] = $this->createPlayer();

        $this->quickEdit('player', (int) $user['id'], ['name' => $other['username']], $admin);
        $this->assertSame($user['username'], $this->loadUser((int) $user['id'])['username']);

        $this->quickEdit('player', (int) $user['id'], ['name' => 'no<good'], $admin);
        $this->assertSame($user['username'], $this->loadUser((int) $user['id'])['username']);

        $this->quickEdit('player', (int) $user['id'], ['name' => 'Fresh_Name'], $admin);
        $this->assertSame('Fresh_Name', $this->loadUser((int) $user['id'])['username']);
    }

    public function testAllianceValueTaken(): void
    {
        $this->db->insert('INSERT INTO %%ALLIANCE%% SET ally_name = :n, ally_tag = :t, ally_universe = 1, ally_owner = 0, ally_register_time = 0;', [
            ':n' => 'Zz Name',
            ':t' => 'ZZT',
        ]);
        $id = (int) $this->db->lastInsertId();
        $reg = $this->registration();

        $this->assertTrue($reg->allianceValueTaken('ally_name', 'Zz Name', 1, $id + 1));
        $this->assertFalse($reg->allianceValueTaken('ally_name', 'Zz Name', 1, $id));
        $this->assertTrue($reg->allianceValueTaken('ally_tag', 'ZZT', 1, $id + 1));
        $this->assertFalse($reg->allianceValueTaken('ally_tag', 'ZZT', 2, $id + 1));
    }

    public function testQuickEditorIgnoresOtherUniverse(): void
    {
        [$admin] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        [$user, $planet] = $this->createPlayer(['computer_tech' => 4], ['metal' => 10]);
        $this->db->update('UPDATE %%USERS%% SET universe = 2 WHERE id = :id;', [':id' => $user['id']]);
        $this->db->update('UPDATE %%PLANETS%% SET universe = 2 WHERE id = :id;', [':id' => $planet['id']]);
        $before = (string) $this->db->selectSingle('SELECT a.password AS p FROM %%ACCOUNTS%% a INNER JOIN %%ACCOUNTS_TO_USERS%% au ON au.account_id = a.id WHERE au.user_id = :u;', [':u' => $user['id']], 'p');

        $this->quickEdit('player', (int) $user['id'], [
            'password'      => 'n3w-secret',
            'computer_tech' => '9',
        ], $admin);
        $this->quickEdit('planet', (int) $planet['id'], ['metal' => '999'], $admin);

        $after = (string) $this->db->selectSingle('SELECT a.password AS p FROM %%ACCOUNTS%% a INNER JOIN %%ACCOUNTS_TO_USERS%% au ON au.account_id = a.id WHERE au.user_id = :u;', [':u' => $user['id']], 'p');
        $this->assertSame($before, $after);
        $this->assertSame(4, (int) $this->loadUser((int) $user['id'])['computer_tech']);
        $this->assertSame(10, (int) $this->loadPlanet((int) $planet['id'])['metal']);
    }

    public function testSourceUrlIsValidatedAsLink(): void
    {
        $LNG = new Language($this->configs, 'en');
        $LNG->includeData(['L18N', 'INGAME', 'ADMIN', 'PUBLIC', 'CUSTOM', 'TECH']);
        $this->state->LNG = $LNG;
        $field = (new ConfigFieldSchema(ConfigFieldSchema::CONFIG_TYPE_BASIC, $this->state, $this->configs))->getField('source_url');

        $this->assertSame('http_url', $field['validate']);
    }

    public function testInstallerRefusesWhenConfigExists(): void
    {
        $root = sys_get_temp_dir() . '/v0inst' . bin2hex(random_bytes(4));
        mkdir($root . '/config', 0777, true);
        file_put_contents($root . '/config/game.php', '<?php // installed');
        try {
            $service = new InstallService($this->db, $this->configs, $this->state, self::container()->get(\App\Game\Bots\BotSpawner::class), $root);
            $result = $service->prepareDatabase([
                'host'     => 'localhost',
                'port'     => 3306,
                'user'     => 'x',
                'dbname'   => 'db',
                'prefix'   => 'uni1_',
                'createdb' => false,
            ], 'pw', 'en');

            $this->assertFalse($result['passed']);
            $this->assertSame('<?php // installed', file_get_contents($root . '/config/game.php'));
            $this->assertFileDoesNotExist($root . '/.env.local');
        } finally {
            @unlink($root . '/config/game.php');
            @rmdir($root . '/config');
            @rmdir($root);
        }
    }
}
