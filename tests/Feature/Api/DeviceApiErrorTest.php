<?php

namespace Tests\Feature\Api;

use App\Models\Device;
use App\Models\MonitoringChannel;
use App\Support\ApiErrors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class DeviceApiErrorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => true]);
    }

    public function test_missing_device_token_returns_consistent_json(): void
    {
        $this->postJson(route('api.device.heartbeat'))
            ->assertUnauthorized()
            ->assertExactJson([
                'ok' => false,
                'error' => 'device_token_required',
                'message' => 'Device token is required.',
            ]);
    }

    public function test_invalid_device_token_returns_consistent_json(): void
    {
        $this->postJson(route('api.device.heartbeat'), [], [
            'X-Device-Token' => 'not-a-real-token',
        ])
            ->assertUnauthorized()
            ->assertExactJson([
                'ok' => false,
                'error' => 'invalid_device_token',
                'message' => 'Invalid device token.',
            ]);
    }

    public function test_validation_errors_return_consistent_json_without_debug_leak(): void
    {
        $device = Device::factory()->create();

        $payload = $this->postJson(route('api.device.measurements'), [
            'power_factor' => 2.5,
            'wifi_rssi' => 10,
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertUnprocessable()
            ->assertJson([
                'ok' => false,
                'error' => 'validation_failed',
            ])
            ->json();

        $this->assertArrayHasKey('message', $payload);
        $this->assertIsString($payload['message']);
        $this->assertArrayNotHasKey('trace', $payload);
        $this->assertArrayNotHasKey('exception', $payload);
        $this->assertArrayNotHasKey('file', $payload);
        $this->assertArrayNotHasKey('line', $payload);
        $this->assertArrayNotHasKey('errors', $payload);
    }

    public function test_missing_channel_on_device_with_no_channels_returns_422(): void
    {
        $device = Device::factory()->create();

        $this->postJson(route('api.device.measurements'), [
            'power' => 100,
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertUnprocessable()
            ->assertExactJson([
                'ok' => false,
                'error' => 'invalid_request',
                'message' => 'No enabled channels exist on this device. Send channel_id. Valid channel_id values: none.',
            ]);
    }

    public function test_channel_belonging_to_another_device_returns_invalid_request(): void
    {
        $device = Device::factory()->create();
        $ownChannel = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'ct_input' => 1,
        ]);
        $other = Device::factory()->create();
        $foreignChannel = MonitoringChannel::factory()->create([
            'device_id' => $other->id,
            'ct_input' => 1,
        ]);

        $this->postJson(route('api.device.measurements'), [
            'channel_id' => $foreignChannel->id,
            'power' => 100,
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertUnprocessable()
            ->assertExactJson([
                'ok' => false,
                'error' => 'invalid_request',
                'message' => 'channel_id '.$foreignChannel->id.' does not belong to this device. Valid channel_id values: '.$ownChannel->id.'.',
            ]);
    }

    public function test_renderer_hides_internal_error_details_and_logs(): void
    {
        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'API request failed'
                    && ($context['exception'] ?? null) === 'Database blew up at /secret/path.php:99'
                    && ($context['exception_class'] ?? null) === RuntimeException::class;
            });

        $response = ApiErrors::render(
            new RuntimeException('Database blew up at /secret/path.php:99'),
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame([
            'ok' => false,
            'error' => 'server_error',
            'message' => 'Something went wrong. Please try again later.',
        ], $response->getData(true));
    }

    public function test_renderer_maps_maintenance_mode_to_503_json(): void
    {
        $response = ApiErrors::render(
            new HttpException(503, 'Service Unavailable'),
        );

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame([
            'ok' => false,
            'error' => 'maintenance',
            'message' => 'The service is temporarily unavailable for maintenance.',
        ], $response->getData(true));
    }

    public function test_renderer_maps_validation_exception(): void
    {
        $response = ApiErrors::render(
            ValidationException::withMessages([
                'voltage' => 'The voltage field must be a number.',
            ]),
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame([
            'ok' => false,
            'error' => 'validation_failed',
            'message' => 'The voltage field must be a number.',
        ], $response->getData(true));
    }

    public function test_renderer_maps_not_found_http_exception(): void
    {
        $response = ApiErrors::render(new NotFoundHttpException('Nope'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([
            'ok' => false,
            'error' => 'not_found',
            'message' => 'Nope',
        ], $response->getData(true));
    }

    public function test_api_maintenance_mode_returns_consistent_json(): void
    {
        $this->artisan('down');

        try {
            $this->getJson(route('api.device.config'))
                ->assertStatus(503)
                ->assertExactJson([
                    'ok' => false,
                    'error' => 'maintenance',
                    'message' => 'The service is temporarily unavailable for maintenance.',
                ]);
        } finally {
            $this->artisan('up');
        }
    }
}
