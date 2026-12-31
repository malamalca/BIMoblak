<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Mcp\ToolRegistry;

/** Projects, assignments and the overview over MCP. */
class McpProjectToolsTest extends CdeTestCase
{
    private const WRITE = ['dry_run' => false];

    public function testCreateAndUpdateProject(): void
    {
        $this->link();
        $data = ['no' => ' 2026-01 ', 'title' => 'New building'];
        $projects = $this->fetchTable('Projects');
        $before = $projects->find()->count();
        $this->assertTrue($this->cdeCall('create_cde_project', $data)['dry_run']);
        $this->assertSame($before, $projects->find()->count());
        $this->denied('create_cde_project', self::WRITE + $data, USER_COMMON);
        $this->denied('create_cde_project', self::WRITE + $data + ['company_id' => self::OTHER]);
        $created = $this->cdeCall('create_cde_project', self::WRITE + $data)['result'];
        $this->assertSame('2026-01', $created['no']);
        $this->assertTrue($created['active']);
        $this->assertSame(COMPANY_FIRST, $projects->get($created['project_id'])->owner_id);
        $this->denied('create_cde_project', self::WRITE + $data);
        $unlinked = $this->cdeCall('list_cde_projects', ['unlinked' => true]);
        $this->assertContains($created['project_id'], array_column($unlinked['items'], 'project_id'));
        $this->assertSame(0, $this->cdeCall('list_cde_projects', ['unlinked' => true], USER_COMMON)['total']);

        $id = ['project_id' => $created['project_id']];
        $this->denied('update_cde_project', self::WRITE + $id + ['title' => ' ']);
        $this->denied('update_cde_project', self::WRITE + $id + ['title' => 'X'], USER_COMMON);
        $this->cdeCall('update_cde_project', self::WRITE + $id + ['active' => false]);
        $this->denied('create_cde_space', $id);
        $updated = $this->cdeCall('update_cde_project', self::WRITE + $id + ['active' => true, 'title' => 'Renamed']);
        $this->assertSame(['2026-01', 'Renamed', true], array_values(array_slice($updated['result'], 1)));
    }

    public function testMembersAndOverview(): void
    {
        $this->link();
        $this->cdeCall('remove_cde_member', self::WRITE + ['user_id' => USER_COMMON]);
        $members = $this->cdeCall('list_cde_members');
        $this->assertSame([], $members['items']);
        $this->assertSame([['user_id' => USER_COMMON, 'name' => 'Regular User']], $members['candidates']);
        $this->assertContains('ARC', $members['disciplines']);
        $member = ['user_id' => USER_COMMON, 'role' => 'contributor', 'stages' => ['PZI']];
        $this->denied('set_cde_member', self::WRITE + $member);
        $this->denied('set_cde_member', self::WRITE + ['discipline' => 'XYZ'] + $member);
        $this->denied('set_cde_member', self::WRITE + ['stages' => []] + $member + ['discipline' => 'ARC']);
        $this->denied('set_cde_member', self::WRITE + ['stages' => ['NOPE']] + $member + ['discipline' => 'ARC']);
        $this->denied('set_cde_member', self::WRITE + ['role' => 'owner'] + $member);
        $this->denied('set_cde_member', self::WRITE + ['user_id' => USER_ADMIN, 'role' => 'viewer'] + $member);
        $this->denied('set_cde_member', self::WRITE + ['user_id' => self::OTHER, 'role' => 'viewer'] + $member);
        $this->cdeCall('set_cde_member', $member + ['discipline' => 'ARC']);
        $this->denied('get_cde_project', [], USER_COMMON);
        $this->cdeCall('set_cde_member', self::WRITE + $member + ['discipline' => 'ARC']);
        $this->assertSame('ARC', $this->cdeCall('get_cde_project', [], USER_COMMON)['discipline']);
        foreach (['list_cde_members' => [], 'set_cde_member' => $member] as $name => $args) {
            $this->denied($name, $args, USER_COMMON);
        }
        $changed = $this->cdeCall('set_cde_member', self::WRITE + ['role' => 'viewer'] + $member)['result'];
        $this->assertSame('contributor', $changed['previous']['cde_role']);
        $this->assertNull($changed['discipline']);
        $this->assertSame(1, $this->cdeCall('list_cde_members')['total']);

        $file = ['stage' => 'PZI', 'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review'];
        $revision = $this->cdeCall('submit_cde_file', self::WRITE + $file)['result']['revision_id'];
        $overview = $this->cdeCall('get_cde_overview');
        $this->assertSame(1, $overview['counts']['reviews']);
        $this->assertSame($revision, $overview['tasks']['items'][0]['id']);
        $this->assertCount(2, $overview['team']);
        $this->assertSame(COMPANY_FIRST, $overview['company']['id']);
        $this->assertSame(0, $this->cdeCall('get_cde_overview', ['stage' => 'DGD'])['counts']['registered']);
        $limited = $this->cdeCall('get_cde_overview', [], USER_COMMON);
        $this->assertSame(0, $limited['counts']['registered']);
        $this->assertSame([], $limited['tasks']['items']);
        $this->assertCount(1, $limited['team']);
        $this->denied('get_cde_overview', ['stage' => 'DGD'], USER_COMMON);
        $this->cdeCall('remove_cde_member', self::WRITE + ['user_id' => USER_COMMON]);
        $this->denied('get_cde_project', [], USER_COMMON);
        $this->denied('remove_cde_member', self::WRITE + ['user_id' => USER_COMMON]);
    }

    public function testToolSchemasAreConsistent(): void
    {
        $this->link();
        $tools = (new ToolRegistry())->descriptors($this->mcpContext());
        $names = array_column($tools, 'name');
        $this->assertSame($names, array_unique($names));
        $guide = file_get_contents(ROOT . '/docs/MCP.md');
        foreach ($tools as $tool) {
            $this->assertStringContainsString('`' . $tool['name'] . '`', $guide);
            $this->assertStringNotContainsString('CDE CDE', $tool['title']);
            $properties = (array)$tool['inputSchema']['properties'];
            $this->assertSame([], array_diff($tool['inputSchema']['required'], array_keys($properties)));
            foreach ($properties as $spec) {
                $this->assertContains($spec['type'], ['string', 'boolean', 'integer', 'array', 'object']);
            }
        }
        $reader = array_column((new ToolRegistry())->descriptors($this->mcpContext(USER_COMMON, 'read')), 'name');
        $this->assertContains('list_cde_annotations', $reader);
        $this->assertNotContains('annotate_cde_revision', $reader);
        $this->assertNotContains('list_cde_members', $reader);
    }
}
