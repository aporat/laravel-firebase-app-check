<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Tests;

use Aporat\FirebaseAppCheck\FirebaseAppCheckServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * A placeholder service account: enough for the registry to accept the
     * project and for the SDK to build a factory. Nothing here ever reaches
     * Firebase.
     *
     * @return array<string, string>
     */
    public static function serviceAccount(string $projectId = 'test-project'): array
    {
        static $privateKey = null;

        if ($privateKey === null) {
            // The SDK refuses an empty key, so mint a throwaway one per
            // process. It signs nothing: no test reaches Firebase.
            $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($resource, $privateKey);
        }

        return [
            'type' => 'service_account',
            'project_id' => $projectId,
            'client_email' => "firebase-adminsdk@{$projectId}.iam.gserviceaccount.com",
            'client_id' => '1234567890',
            'private_key_id' => 'abc123',
            'private_key' => $privateKey,
        ];
    }

    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [FirebaseAppCheckServiceProvider::class];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('firebase-app-check.projects', [
            'MyApp' => ['credentials' => json_encode(self::serviceAccount())],
            'MyAppAndroid' => 'MyApp',
            'Other' => ['credentials' => self::serviceAccount('other-project')],
            'Broken' => ['credentials' => '{"type":"api_key"}'],
            'Empty' => ['credentials' => ''],
        ]);
        $app['config']->set('firebase-app-check.project.header', 'X-App-Name');
        $app['config']->set('firebase-app-check.project.default', null);
    }
}
