<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Tests;

use Aporat\FirebaseAppCheck\Exceptions\ProjectNotConfigured;
use Aporat\FirebaseAppCheck\Projects;
use Kreait\Firebase\Factory;
use Symfony\Component\Cache\Adapter\Psr16Adapter;

final class ProjectsTest extends TestCase
{
    private Projects $projects;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projects = $this->app->make(Projects::class);
    }

    public function test_it_lists_every_configured_name_including_aliases(): void
    {
        self::assertSame(['MyApp', 'MyAppAndroid', 'Other', 'Broken', 'Empty'], $this->projects->names());
    }

    public function test_it_reads_credentials_from_json_arrays_and_files(): void
    {
        self::assertSame('test-project', $this->projects->projectId('MyApp'));
        self::assertSame('other-project', $this->projects->projectId('Other'));

        $file = tempnam(sys_get_temp_dir(), 'sa');
        self::assertIsString($file);
        file_put_contents($file, json_encode(self::serviceAccount('from-file')));
        config(['firebase-app-check.projects.FromFile' => ['credentials' => $file]]);

        try {
            self::assertTrue($this->projects->has('FromFile'));
            self::assertSame('from-file', $this->projects->projectId('FromFile'));
        } finally {
            unlink($file);
        }
    }

    public function test_an_alias_is_served_by_the_project_it_points_at(): void
    {
        self::assertTrue($this->projects->has('MyAppAndroid'));
        self::assertSame('MyApp', $this->projects->canonical('MyAppAndroid'));
        self::assertSame('test-project', $this->projects->projectId('MyAppAndroid'));
        self::assertSame($this->projects->factory('MyApp'), $this->projects->factory('MyAppAndroid'));
    }

    public function test_unknown_empty_and_non_service_account_credentials_are_not_configured(): void
    {
        self::assertFalse($this->projects->has('Nope'));
        self::assertFalse($this->projects->has('Empty'));
        self::assertFalse($this->projects->has('Broken'));
        self::assertNull($this->projects->projectId('Nope'));

        config(['firebase-app-check.projects.MissingFile' => ['credentials' => '/nonexistent/service-account.json']]);
        self::assertFalse($this->projects->has('MissingFile'));
    }

    public function test_building_a_factory_for_a_missing_or_broken_project_throws(): void
    {
        try {
            $this->projects->factory('Nope');
            self::fail('Expected ProjectNotConfigured');
        } catch (ProjectNotConfigured $e) {
            self::assertStringContainsString("'Nope'", $e->getMessage());
        }

        try {
            $this->projects->factory('Broken');
            self::fail('Expected ProjectNotConfigured');
        } catch (ProjectNotConfigured $e) {
            self::assertStringContainsString('not a service account', $e->getMessage());
        }
    }

    public function test_an_alias_loop_is_reported_rather_than_spun_on(): void
    {
        config(['firebase-app-check.projects.A' => 'B', 'firebase-app-check.projects.B' => 'A']);

        self::assertFalse($this->projects->has('A'));

        $this->expectException(ProjectNotConfigured::class);
        $this->projects->canonical('A');
    }

    public function test_factories_are_memoised_until_flushed(): void
    {
        $first = $this->projects->factory('MyApp');

        self::assertInstanceOf(Factory::class, $first);
        self::assertSame($first, $this->projects->factory('MyApp'));

        $this->projects->flush();

        self::assertNotSame($first, $this->projects->factory('MyApp'));
    }

    public function test_both_of_the_sdk_key_caches_are_pointed_at_the_store(): void
    {
        $factory = $this->projects->factory('MyApp');

        foreach (['verifierCache', 'keySetCache'] as $property) {
            $cache = (new \ReflectionProperty($factory, $property))->getValue($factory);

            self::assertInstanceOf(Psr16Adapter::class, $cache, $property);
        }
    }
}
