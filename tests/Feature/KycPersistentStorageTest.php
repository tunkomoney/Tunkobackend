<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\KycController;
use Illuminate\Http\Request;
use Tests\TestCase;

class KycPersistentStorageTest extends TestCase
{
    public function test_production_uploads_are_blocked_without_the_private_volume(): void
    {
        $original = getenv('RAILWAY_VOLUME_MOUNT_PATH');
        $this->app->instance('env', 'production');

        try {
            putenv('RAILWAY_VOLUME_MOUNT_PATH');
            $controller = app(KycController::class);
            $request = Request::create('/api/v1/kyc/document', 'POST');
            $this->assertSame(503, $controller->uploadDocument($request)->getStatusCode());
            $this->assertSame(503, $controller->uploadSelfie($request)->getStatusCode());

            putenv('RAILWAY_VOLUME_MOUNT_PATH=/wrong/mount');
            $this->assertSame(503, $controller->uploadDocument($request)->getStatusCode());
        } finally {
            $original === false ? putenv('RAILWAY_VOLUME_MOUNT_PATH') : putenv('RAILWAY_VOLUME_MOUNT_PATH='.$original);
        }
    }
}
