<?php

namespace Tests\Feature;

use App\Enums\Agent;
use App\Models\ChatSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LunaAgentTest extends TestCase
{
    use RefreshDatabase;

    private const AURA = 'http://aura.test';

    private const LUNA = 'http://luna.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.aura_agent' => ['base_url' => self::AURA, 'service_key' => 'aura-key', 'support_key' => null, 'timeout' => 5],
            'services.luna_agent' => ['base_url' => self::LUNA, 'service_key' => 'luna-key', 'timeout' => 5],
        ]);
    }

    public function test_new_session_with_agent_luna_is_answered_by_luna(): void
    {
        $this->fakeAgents();
        Sanctum::actingAs($user = $this->userWithPassport());

        $response = $this->postJson('/api/chat', ['message' => 'ต้องแจ้งเหตุละเมิดข้อมูลภายในกี่ชั่วโมง', 'agent' => 'luna'])
            ->assertCreated()
            ->assertJsonPath('agent', 'luna')
            ->assertJsonPath('message.content', 'ภายใน **72 ชั่วโมง** ค่ะ');

        $session = ChatSession::findOrFail($response->json('session_id'));
        $this->assertSame(Agent::Luna, $session->agent);
        $this->assertSame('luna_agent', $session->messages()->latest('id')->first()->metadata['engine']);

        Http::assertSent(fn (Request $r) => $r->url() === self::LUNA.'/v1/chat'
            && $r->header('X-Service-Key') === ['luna-key']
            && $r['thread_id'] === $session->agent_thread_id);
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::AURA));
    }

    public function test_user_without_passport_asks_luna_as_guest(): void
    {
        $this->fakeAgents();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/chat', ['message' => 'พยานได้รับค่าป่วยการเท่าไร', 'agent' => 'luna'])->assertCreated();

        Http::assertSent(fn (Request $r) => $r->url() === self::LUNA.'/v1/chat'
            && ! $r->hasHeader('Authorization')
            && preg_match('/^[0-9a-f-]{36}$/', $r['thread_id']) === 1);
    }

    public function test_luna_is_unavailable_until_configured(): void
    {
        config(['services.luna_agent' => ['base_url' => null, 'service_key' => null, 'timeout' => 5]]);
        Sanctum::actingAs($this->userWithPassport());
        Http::fake();

        $this->postJson('/api/chat', ['message' => 'hi', 'agent' => 'luna'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'AGENT_UNAVAILABLE');

        Http::assertNothingSent();
    }

    public function test_open_webui_model_id_maps_to_luna(): void
    {
        $this->assertSame('luna-agent', Agent::Luna->modelId());
        $this->assertSame(Agent::Luna, Agent::fromModelId('luna-agent'));
    }

    private function userWithPassport(): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'passport_access_token' => 'passport-token',
            'passport_token_expires_at' => now()->addHour(),
        ])->save();

        return $user;
    }

    private function fakeAgents(): void
    {
        $sse = implode('', [
            "event: status\r\ndata: {\"text\": \"กำลังค้นเอกสาร...\"}\r\n\r\n",
            "event: token\r\ndata: {\"text\": \"ภายใน\"}\r\n\r\n",
            "event: token\r\ndata: {\"text\": \" **72 ชั่วโมง** ค่ะ\"}\r\n\r\n",
            "event: done\r\ndata: {\"thread_id\": \"x\", \"tools_used\": [], \"latency_ms\": 4200}\r\n\r\n",
        ]);

        Http::fake([
            self::AURA.'/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream']),
            self::LUNA.'/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream']),
        ]);
    }
}
