<?php

namespace Tests\Feature;

use App\Models\BiometricServer;
use App\Services\Biometric\BioTimeClient;
use App\Services\Biometric\BioTimeException;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class BioTimeClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    private function client(array $overrides = []): BioTimeClient
    {
        return new BioTimeClient(new BiometricServer($overrides + [
            'name' => 'Office',
            'base_url' => 'http://biotime.test:8081/',
            'auth_type' => 'jwt',
            'username' => 'api',
            'password' => 'secret',
            'timezone' => 'Asia/Dubai',
        ]));
    }

    private function page(array $rows, ?string $next = null): array
    {
        return ['count' => 3, 'next' => $next, 'previous' => null, 'msg' => '', 'code' => 0, 'data' => $rows];
    }

    public function test_it_reads_every_page_with_one_login_and_local_times(): void
    {
        Http::fake([
            '*/jwt-api-token-auth/' => Http::response(['token' => 'abc']),
            '*/iclock/api/transactions/*' => Http::sequence()
                ->push($this->page([['id' => 1], ['id' => 2]], 'http://10.0.0.5/internal?page=2'))
                ->push($this->page([['id' => 3]])),
        ]);

        $rows = iterator_to_array($this->client()->transactions(
            Carbon::parse('2026-12-27 04:00:00', 'UTC'),
            Carbon::parse('2026-12-27 05:00:00', 'UTC'),
            2
        ), false);

        $this->assertSame([1, 2, 3], array_column($rows, 'id'));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'http://biotime.test:8081/iclock/api/transactions/?')
            && $r->hasHeader('Authorization', 'JWT abc')
            && $r['start_time'] === '2026-12-27 08:00:00'
            && $r['end_time'] === '2026-12-27 09:00:00'
            && (int) $r['page'] === 2);
    }

    public function test_it_logs_in_again_when_the_token_has_expired(): void
    {
        Http::fake([
            '*/jwt-api-token-auth/' => Http::sequence()->push(['token' => 'old'])->push(['token' => 'new']),
            '*/personnel/api/employees/*' => Http::sequence()
                ->push(['detail' => 'expired'], 401)
                ->push($this->page([['emp_code' => '7']])),
        ]);

        $this->assertCount(1, iterator_to_array($this->client()->employees(), false));
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'JWT new'));
    }

    public function test_token_auth_uses_its_own_endpoint_and_scheme(): void
    {
        Http::fake([
            '*test:8081/api-token-auth/' => Http::response(['token' => 'abc']),
            '*/iclock/api/transactions/*' => Http::response($this->page([['id' => 1]])),
        ]);

        $this->assertSame(['id' => 1], $this->client(['auth_type' => 'token'])->testConnection()['sample']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Token abc'));
    }

    public function test_wrong_credentials_are_reported_without_retrying(): void
    {
        Http::fake(['*/jwt-api-token-auth/' => Http::response([], 400)]);

        try {
            $this->client()->testConnection();
            $this->fail('Expected a BioTimeException.');
        } catch (BioTimeException $e) {
            $this->assertSame('BioTime rejected the username or password.', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_temporary_server_errors_are_retried(): void
    {
        Http::fake([
            '*/jwt-api-token-auth/' => Http::response(['token' => 'abc']),
            '*/iclock/api/transactions/*' => Http::sequence()->push('', 503)->push($this->page([['id' => 1]])),
        ]);

        $this->assertSame(3, $this->client()->testConnection()['total_transactions']);
    }

    public function test_an_unreachable_server_is_reported(): void
    {
        Http::fake(['*' => Http::failedConnection()]);

        $this->expectException(BioTimeException::class);
        $this->expectExceptionMessage('Could not reach the BioTime server');
        $this->client()->testConnection();
    }

    public function test_an_html_response_is_not_treated_as_empty(): void
    {
        Http::fake([
            '*/jwt-api-token-auth/' => Http::response(['token' => 'abc']),
            '*/iclock/api/transactions/*' => Http::response('<html>login</html>'),
        ]);

        $this->expectException(BioTimeException::class);
        $this->client()->testConnection();
    }

    public function test_a_repeated_page_stops_the_read(): void
    {
        Http::fake([
            '*/jwt-api-token-auth/' => Http::response(['token' => 'abc']),
            '*/personnel/api/employees/*' => Http::response($this->page([['id' => 1]], 'more')),
        ]);

        $this->expectException(BioTimeException::class);
        iterator_to_array($this->client()->employees(), false);
    }

    public function test_the_command_lists_field_names_but_not_values(): void
    {
        config(['services.biotime' => [
            'base_url' => 'http://biotime.test', 'auth_type' => 'jwt',
            'username' => 'api', 'password' => 'secret', 'timezone' => 'Asia/Dubai',
        ]]);
        Http::fake([
            '*/jwt-api-token-auth/' => Http::response(['token' => 'abc']),
            '*/iclock/api/transactions/*' => Http::response($this->page([['emp_code' => 'E-77', 'punch_time' => 'x']])),
        ]);

        $this->artisan('biometric:test-connection')
            ->expectsOutputToContain('Transaction fields: emp_code, punch_time')
            ->doesntExpectOutputToContain('E-77')
            ->assertSuccessful();
    }
}
