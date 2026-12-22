<?php

declare(strict_types=1);

namespace Polis\Tests\Unit\Services\Messaging;

use App\Models\Messaging\Message;
use Illuminate\Config\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Polis\Contracts\Models\Messaging\CanReceiveMessageContract;
use Polis\Contracts\Models\Messaging\CanReceiveSlackNotificationsContract;
use Polis\Services\Messaging\SendSlackNotificationService;
use Polis\Tests\TestCase;

/**
 * Tests for {@see SendSlackNotificationService}.
 *
 * As of the jolicode/slack-php-api removal, the service posts to the Slack
 * Web API `chat.postMessage` endpoint directly via Laravel's HTTP client
 * (Illuminate\Support\Facades\Http). jolicode transitively pinned
 * jane-php/open-api-runtime ^7, which carried an unpatchable CVE that failed
 * downstream `composer audit` gates; the dependency was dropped entirely.
 *
 * These tests pin the wire format (endpoint URL, bearer auth, form payload)
 * so the behavior-preserving swap is locked in, and additionally cover:
 *   - the 0.2.0 de-hardcoded `username` resolution
 *     (config('polis.slack.username', config('app.name'))),
 *   - the boolean return contract for ok / non-ok Slack responses,
 *   - the non-receiver guard path returning false without any HTTP call.
 */
final class SendSlackNotificationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Ensure the App\Models\Messaging\Message FQN exists in the
        // autoloader before the service-under-test references it. The
        // package's Polis\Models\Messaging\Message is the real concrete;
        // the fixture autoloader provided by Polis\Tests\Fixtures aliases
        // it under App\* when not already present.
        if (! class_exists(Message::class, false)) {
            class_alias(
                \Polis\Models\Messaging\Message::class,
                Message::class,
            );
        }
    }

    public function test_posts_to_slack_chat_post_message_with_bearer_token_and_payload(): void
    {
        Http::fake([
            'slack.com/api/chat.postMessage' => Http::response(['ok' => true], 200),
        ]);

        config(['polis.slack.username' => 'Custom Bot Name']);

        $receiver = $this->receiver();
        $message = $this->message('hello');

        $service = new SendSlackNotificationService;
        $result = $service->sendMessage($receiver, $message);

        $this->assertTrue($result);

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://slack.com/api/chat.postMessage'
                && $request->hasHeader('Authorization', 'Bearer test-slack-key')
                && $request->isForm()
                && $request['channel'] === '#alerts'
                && $request['text'] === 'hello'
                && $request['username'] === 'Custom Bot Name';
        });
    }

    public function test_includes_mrkdwn_blocks_when_slack_text_present(): void
    {
        Http::fake([
            'slack.com/api/chat.postMessage' => Http::response(['ok' => true], 200),
        ]);

        $receiver = $this->receiver();
        $message = $this->message('subject', ['slack_text' => 'some *bold* text']);

        $service = new SendSlackNotificationService;
        $service->sendMessage($receiver, $message);

        Http::assertSent(function (Request $request) {
            $expectedBlocks = json_encode([
                [
                    'type' => 'text',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => 'some *bold* text',
                    ],
                ],
            ]);

            return $request['blocks'] === $expectedBlocks;
        });
    }

    public function test_username_falls_back_to_app_name_when_polis_slack_username_key_absent(): void
    {
        Http::fake([
            'slack.com/api/chat.postMessage' => Http::response(['ok' => true], 200),
        ]);

        // Simulate a consumer that never set POLIS_SLACK_USERNAME — the
        // merged config slot is absent and the service-under-test must
        // fall back to app.name. This is the realistic "no override" path.
        //
        // Note: Illuminate's Repository::offsetUnset on a nested dotted key
        // sets the leaf to null rather than removing it. So we rebuild the
        // repository from a copy of the existing config minus the slot.
        $all = config()->all();
        if (isset($all['polis']['slack']['username'])) {
            unset($all['polis']['slack']['username']);
        }
        $this->app->instance('config', new Repository($all));
        config(['app.name' => 'My Consumer App']);

        $service = new SendSlackNotificationService;
        $service->sendMessage($this->receiver(), $this->message('hello'));

        Http::assertSent(fn (Request $request) => $request['username'] === 'My Consumer App');
    }

    public function test_username_uses_polis_slack_username_when_set(): void
    {
        Http::fake([
            'slack.com/api/chat.postMessage' => Http::response(['ok' => true], 200),
        ]);

        config([
            'polis.slack.username' => 'Custom Bot Name',
            'app.name' => 'Should Not Be Used',
        ]);

        $service = new SendSlackNotificationService;
        $service->sendMessage($this->receiver(), $this->message('hello'));

        Http::assertSent(fn (Request $request) => $request['username'] === 'Custom Bot Name');
    }

    public function test_returns_false_when_slack_reports_not_ok(): void
    {
        // Slack signals failures as HTTP 200 with {"ok": false, ...}.
        Http::fake([
            'slack.com/api/chat.postMessage' => Http::response(['ok' => false, 'error' => 'channel_not_found'], 200),
        ]);

        $service = new SendSlackNotificationService;
        $result = $service->sendMessage($this->receiver(), $this->message('hello'));

        $this->assertFalse($result);
    }

    public function test_returns_false_when_slack_returns_http_error(): void
    {
        Http::fake([
            'slack.com/api/chat.postMessage' => Http::response(['ok' => false], 500),
        ]);

        $service = new SendSlackNotificationService;
        $result = $service->sendMessage($this->receiver(), $this->message('hello'));

        $this->assertFalse($result);
    }

    public function test_returns_false_and_sends_nothing_for_non_slack_receiver(): void
    {
        Http::fake();

        // A receiver that satisfies the base contract but is NOT a
        // CanReceiveSlackNotificationsContract must short-circuit to false
        // without issuing any HTTP request.
        $receiver = Mockery::mock(CanReceiveMessageContract::class);

        $service = new SendSlackNotificationService;
        $result = $service->sendMessage($receiver, $this->message('hello'));

        $this->assertFalse($result);
        Http::assertNothingSent();
    }

    /**
     * Builds a Slack-capable receiver mock.
     */
    private function receiver(): CanReceiveSlackNotificationsContract
    {
        $receiver = Mockery::mock(CanReceiveSlackNotificationsContract::class);
        $receiver->shouldReceive('canReceiveMessage')->andReturn(true);
        $receiver->shouldReceive('getSlackKey')->andReturn('test-slack-key');
        $receiver->shouldReceive('getSlackChannel')->andReturn('#alerts');

        return $receiver;
    }

    /**
     * Builds a message mock with the given subject and optional data.
     *
     * @param  array<string, mixed>  $data
     */
    private function message(string $subject, array $data = []): Message
    {
        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getAttribute')->with('subject')->andReturn($subject);
        $message->subject = $subject;
        $message->data = $data;

        return $message;
    }
}
