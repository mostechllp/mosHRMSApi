<?php

namespace Tests\Feature;

use App\Models\BiometricPunch;
use App\Models\BiometricServer;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BiometricSchemaTest extends TestCase
{
    private object $tables;
    private object $columns;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['companies', 'users', 'attendance_logs'] as $name) {
            Schema::create($name, fn (Blueprint $table) => $table->id());
        }

        $this->tables = require database_path('migrations/2026_12_27_000001_create_biometric_tables.php');
        $this->columns = require database_path('migrations/2026_12_27_000002_add_source_to_attendance_logs_table.php');
        $this->tables->up();
        $this->columns->up();
    }

    private function server(): BiometricServer
    {
        return BiometricServer::create([
            'name' => 'Office', 'base_url' => 'http://biotime.test', 'username' => 'api', 'password' => 'secret',
        ]);
    }

    public function test_the_password_is_encrypted_and_hidden(): void
    {
        $server = $this->server();

        $this->assertNotSame('secret', DB::table('biometric_servers')->value('password'));
        $this->assertSame('secret', $server->fresh()->password);
        $this->assertArrayNotHasKey('password', $server->toArray());
    }

    public function test_the_same_transaction_cannot_be_stored_twice(): void
    {
        $punch = ['transaction_id' => 10, 'emp_code' => '7', 'punch_time' => '2026-12-27 09:01:02', 'raw' => ['id' => 10]];
        $server = $this->server();
        $server->punches()->create($punch);

        $this->assertSame('2026-12-27 09:01:02', BiometricPunch::first()->toArray()['punch_time']);
        $this->expectException(QueryException::class);
        $server->punches()->create($punch);
    }

    public function test_rollback_keeps_the_timezone_column(): void
    {
        $this->assertTrue(Schema::hasColumns('attendance_logs', ['timezone', 'source']));

        $this->columns->down();
        $this->tables->down();

        $this->assertTrue(Schema::hasColumn('attendance_logs', 'timezone'));
        $this->assertFalse(Schema::hasColumn('attendance_logs', 'source'));
        $this->assertFalse(Schema::hasTable('biometric_servers'));
    }
}
