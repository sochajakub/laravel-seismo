<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Route;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class JobDataAndRequestBodyTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
        config()->set('seismo.telemetry.job_data', true);
        config()->set('seismo.requests.body', true);
    }

    public function test_job_span_carries_scrubbed_constructor_arguments(): void
    {
        $user = (new JobDataUser)->forceFill(['id' => 7, 'email' => 'player@example.com']);
        $job = new JobWithData(5, ['amount' => 10, 'password' => 'hunter2'], new JobDataStatistic(3), $user);

        $this->assertSame([
            'type' => 'JOB',
            'label' => JobWithData::class,
            'meta' => [
                'userId' => 5,
                'data' => ['amount' => 10, 'password' => '[REDACTED]'],
                'statistic' => ['@class' => JobDataStatistic::class, 'value' => 3],
                'user' => ['@class' => JobDataUser::class, 'id' => 7],
            ],
        ], $this->jobSpans($job)[0]);
    }

    public function test_job_data_is_left_out_when_disabled_or_when_the_job_is_encrypted(): void
    {
        $this->assertArrayNotHasKey('meta', $this->jobSpans(new EncryptedJobWithData('secret text'))[0]);

        config()->set('seismo.telemetry.job_data', false);
        $this->assertArrayNotHasKey('meta', $this->jobSpans(new JobWithText('text'))[0]);
    }

    public function test_long_job_data_keeps_a_preview_within_the_limit(): void
    {
        $meta = $this->jobSpans(new JobWithText(str_repeat('"a\\', 5000)))[0]['meta'];

        $this->assertStringStartsWith('"a\\"a\\', $meta['text']);
        $this->assertTrue($meta['_truncated']);
        $this->assertLessThanOrEqual(2048, strlen((string) json_encode($meta)));
    }

    public function test_job_data_of_one_request_stops_at_its_budget_but_every_span_stays(): void
    {
        $spans = $this->jobSpans(...array_fill(0, 200, new JobWithText(str_repeat('a', 1500))));

        $this->assertCount(200, $spans);
        $this->assertArrayHasKey('meta', $spans[0]);
        $this->assertArrayNotHasKey('meta', $spans[199]);
        $this->assertLessThan(70_000, strlen((string) json_encode(array_column($spans, 'meta'))));
    }

    public function test_self_referencing_job_data_is_bounded(): void
    {
        $node = new JobDataNode;
        $node->next = $node;

        $span = $this->jobSpans(new JobWithNode($node))[0];

        $this->assertSame(JobDataNode::class, $span['meta']['node']['@class']);
    }

    public function test_request_carries_its_scrubbed_json_body_without_the_query_string(): void
    {
        $request = $this->send(fn () => $this->postJson('/api/v1/body?page=2', ['item_id' => 12, 'password' => 'hunter2', 'nested' => ['count' => 3]]));

        $this->assertSame(['item_id' => 12, 'password' => '[REDACTED]', 'nested' => ['count' => 3]], $request['payload']);
    }

    public function test_form_body_names_uploaded_files_without_their_content(): void
    {
        $request = $this->send(fn () => $this->post('/api/v1/body', [
            'title' => 'Hi',
            'avatar' => UploadedFile::fake()->createWithContent('me.txt', 'file-content'),
        ]));

        $this->assertSame('Hi', $request['payload']['title']);
        $this->assertSame('[FILE me.txt text/plain]', $request['payload']['avatar']);
    }

    public function test_body_is_left_out_when_disabled_or_empty(): void
    {
        $this->assertArrayNotHasKey('payload', $this->send(fn () => $this->postJson('/api/v1/body?page=2')));

        config()->set('seismo.requests.body', false);
        $this->assertArrayNotHasKey('payload', $this->send(fn () => $this->postJson('/api/v1/body', ['item_id' => 12])));
    }

    public function test_long_body_is_cut_to_8_kb(): void
    {
        $body = array_fill_keys(array_map(static fn (int $i): string => "field_$i", range(1, 20)), str_repeat('a', 1000));

        $payload = $this->send(fn () => $this->postJson('/api/v1/body', $body))['payload'];

        $this->assertTrue($payload['_truncated']);
        $this->assertLessThanOrEqual(8192, strlen((string) json_encode($payload)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jobSpans(object ...$jobs): array
    {
        Route::post('/api/v1/jobs', static function () use ($jobs): string {
            foreach ($jobs as $job) {
                event(new JobQueued('redis', 'default', '1', $job, '{}', null));
            }

            return 'ok';
        });

        $this->post('/api/v1/jobs')->assertOk();
        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $spans = array_values(array_filter(end($events)['spans'], static fn (array $span): bool => $span['type'] === 'JOB'));

        return array_map(static fn (array $span): array => array_diff_key($span, ['offset_ms' => 0, 'duration_ms' => 0]), $spans);
    }

    /**
     * @return array<string, mixed>
     */
    private function send(callable $call): array
    {
        Route::post('/api/v1/body', static fn (): string => 'ok');
        $call()->assertOk();
        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());

        return end($events)['request'];
    }
}

final class JobDataUser extends Model {}

final class JobDataNode
{
    public ?self $next = null;
}

final readonly class JobDataStatistic
{
    public function __construct(private int $value) {}
}

final class JobWithData implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly int $userId,
        protected array $data,
        private readonly JobDataStatistic $statistic,
        public JobDataUser $user,
    ) {
        $this->onQueue('low');
    }
}

final class JobWithText implements ShouldQueue
{
    public function __construct(public string $text) {}
}

final class JobWithNode implements ShouldQueue
{
    public function __construct(public JobDataNode $node) {}
}

final class EncryptedJobWithData implements ShouldBeEncrypted, ShouldQueue
{
    public function __construct(public string $text) {}
}
