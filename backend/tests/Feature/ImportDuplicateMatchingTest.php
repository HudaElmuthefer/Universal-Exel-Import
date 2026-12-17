<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\TargetConnection;
use App\Models\TargetSystem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * End-to-end coverage for the "don't duplicate, only complete what's
 * missing" import requirement: matching by a normalized full name (or an
 * explicit identifier column), merging only empty fields, never touching a
 * field that already has data, and stopping for a user decision when the
 * match is ambiguous or conflicting.
 *
 * The "target system" being imported into is a throwaway SQLite file
 * created fresh in setUp() and deleted in tearDown() -- never the app's own
 * database (that one is the separate in-memory SQLite configured in
 * phpunit.xml). Nothing here ever touches a real database.
 */
class ImportDuplicateMatchingTest extends TestCase
{
    use RefreshDatabase;

    private string $targetDbPath;
    private TargetSystem $targetSystem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->targetDbPath = sys_get_temp_dir() . '/import_test_target_' . uniqid() . '.sqlite';
        touch($this->targetDbPath);

        config(['database.connections.import_test_setup' => [
            'driver' => 'sqlite',
            'database' => $this->targetDbPath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        Schema::connection('import_test_setup')->create('employees', function ($table) {
            $table->id();
            $table->string('full_name');
            $table->string('national_id')->nullable();
            $table->string('phone')->nullable();
            $table->string('department')->nullable();
        });

        $user = User::create([
            'name' => 'Tester',
            'email' => 'tester@example.com',
            'password' => 'secret',
            'is_active' => true,
        ]);
        $this->actingAs($user);

        $this->targetSystem = TargetSystem::create([
            'name' => 'Test HR System',
            'code' => 'test_hr',
            'connection_mode' => 'direct_database',
            'is_active' => true,
        ]);
        TargetConnection::create([
            'target_system_id' => $this->targetSystem->id,
            'database_type' => 'sqlite',
            'database_name' => $this->targetDbPath,
        ]);

        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        DB::purge('import_test_setup');
        if (file_exists($this->targetDbPath)) {
            unlink($this->targetDbPath);
        }
        parent::tearDown();
    }

    private function seedEmployee(array $attributes): int
    {
        return (int) DB::connection('import_test_setup')->table('employees')->insertGetId($attributes);
    }

    private function employee(int $id): ?array
    {
        $row = DB::connection('import_test_setup')->table('employees')->where('id', $id)->first();

        return $row ? (array) $row : null;
    }

    /** Build an .xlsx with the given header row + data rows on the fake local disk, return its stored_path. */
    private function storeXlsx(array $headers, array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray($rows, null, 'A2');

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
        (new Xlsx($spreadsheet))->save($tmp);

        $path = 'excel-uploads/' . uniqid() . '.xlsx';
        Storage::disk('local')->put($path, file_get_contents($tmp));
        unlink($tmp);

        return $path;
    }

    private function basePayload(string $storedPath, array $mapping, array $extra = []): array
    {
        return array_merge([
            'target_system_id' => $this->targetSystem->id,
            'table' => 'employees',
            'stored_path' => $storedPath,
            'sheet_name' => null,
            'sheet_index' => 0,
            'header_row' => 1,
            'mapping' => $mapping,
        ], $extra);
    }

    public function test_new_employee_is_created(): void
    {
        $path = $this->storeXlsx(
            ['Name', 'National ID', 'Phone'],
            [['Ahmed Mohammed', '12345', '0770000000']]
        );
        $mapping = ['Name' => 'full_name', 'National ID' => 'national_id', 'Phone' => 'phone'];

        $preview = $this->postJson('/api/import/preview', $this->basePayload($path, $mapping))->json();
        $this->assertSame(1, $preview['summary']['new']);
        $this->assertSame('new', $preview['rows'][0]['status']);

        $execute = $this->postJson('/api/import/execute', $this->basePayload($path, $mapping, [
            'confirm' => true,
            'selected_rows' => [0],
        ]))->json();

        $this->assertSame(1, $execute['created']);
        $this->assertSame(0, $execute['updated']);

        $rows = DB::connection('import_test_setup')->table('employees')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Ahmed Mohammed', $rows[0]->full_name);
        $this->assertSame('12345', $rows[0]->national_id);
    }

    public function test_existing_employee_with_missing_data_is_completed_without_touching_filled_fields(): void
    {
        $id = $this->seedEmployee([
            'full_name' => 'أحمد محمد',
            'national_id' => null,
            'phone' => '0790000000', // already filled -- must never change, and isn't even in this file
            'department' => null,
        ]);

        $path = $this->storeXlsx(
            ['Name', 'National ID', 'Department'],
            [['أحمد محمد', '99887', 'IT']]
        );
        $mapping = ['Name' => 'full_name', 'National ID' => 'national_id', 'Department' => 'department'];

        $preview = $this->postJson('/api/import/preview', $this->basePayload($path, $mapping))->json();
        $this->assertSame(1, $preview['summary']['merge']);
        $this->assertEqualsCanonicalizing(['national_id', 'department'], array_keys($preview['rows'][0]['update_fields']));

        $execute = $this->postJson('/api/import/execute', $this->basePayload($path, $mapping, [
            'confirm' => true,
            'selected_rows' => [0],
        ]))->json();
        $this->assertSame(1, $execute['updated']);
        $this->assertSame(0, $execute['created']);

        $row = $this->employee($id);
        $this->assertSame('99887', $row['national_id']);
        $this->assertSame('IT', $row['department']);
        $this->assertSame('0790000000', $row['phone']); // untouched, not overwritten with '0000000000'

        $this->assertDatabaseHas('audit_logs', ['action' => 'import.row_merged']);
        $log = AuditLog::where('action', 'import.row_merged')->first();
        $this->assertSame('99887', $log->context['fields']['national_id'] ?? null);
    }

    public function test_name_with_different_hamza_and_spacing_matches_same_record(): void
    {
        $id = $this->seedEmployee([
            'full_name' => 'أحمد محمد',
            'national_id' => null,
        ]);

        // Different hamza shape (ا vs أ) and doubled internal spacing.
        $path = $this->storeXlsx(['Name', 'National ID'], [['احمد  محمد', '55555']]);
        $mapping = ['Name' => 'full_name', 'National ID' => 'national_id'];

        $preview = $this->postJson('/api/import/preview', $this->basePayload($path, $mapping))->json();
        $this->assertSame('merge', $preview['rows'][0]['status']);
        $this->assertSame(1, $preview['summary']['merge']);

        $this->postJson('/api/import/execute', $this->basePayload($path, $mapping, [
            'confirm' => true,
            'selected_rows' => [0],
        ]))->assertOk();

        $row = $this->employee($id);
        $this->assertSame('55555', $row['national_id']);

        // Still exactly one employee row -- no duplicate was created.
        $this->assertSame(1, DB::connection('import_test_setup')->table('employees')->count());
    }

    public function test_name_matching_two_records_requires_a_decision(): void
    {
        $this->seedEmployee(['full_name' => 'محمد علي', 'national_id' => null]);
        $this->seedEmployee(['full_name' => 'محمد علي', 'national_id' => null]);

        $path = $this->storeXlsx(['Name', 'National ID'], [['محمد علي', '77777']]);
        $mapping = ['Name' => 'full_name', 'National ID' => 'national_id'];

        $preview = $this->postJson('/api/import/preview', $this->basePayload($path, $mapping))->json();
        $this->assertSame('needs_decision', $preview['rows'][0]['status']);
        $this->assertSame(1, $preview['summary']['needs_decision']);
        $this->assertCount(2, $preview['rows'][0]['match_candidates']);

        // Executing with no decision provided must write nothing for this row.
        $execute = $this->postJson('/api/import/execute', $this->basePayload($path, $mapping, [
            'confirm' => true,
        ]))->json();
        $this->assertSame(0, $execute['created']);
        $this->assertSame(0, $execute['updated']);

        foreach (DB::connection('import_test_setup')->table('employees')->get() as $row) {
            $this->assertNull($row->national_id);
        }
    }

    public function test_reimporting_the_same_file_changes_nothing(): void
    {
        $path = $this->storeXlsx(
            ['Name', 'National ID', 'Phone'],
            [['Ahmed Mohammed', '12345', '0770000000']]
        );
        $mapping = ['Name' => 'full_name', 'National ID' => 'national_id', 'Phone' => 'phone'];
        $payload = fn () => $this->basePayload($path, $mapping, ['confirm' => true, 'selected_rows' => [0]]);

        $this->postJson('/api/import/execute', $payload())->assertOk();
        $this->assertSame(1, DB::connection('import_test_setup')->table('employees')->count());

        $preview = $this->postJson('/api/import/preview', $this->basePayload($path, $mapping))->json();
        $this->assertSame('duplicate', $preview['rows'][0]['status']);
        $this->assertSame(1, $preview['summary']['duplicate']);

        $execute = $this->postJson('/api/import/execute', $payload())->json();
        $this->assertSame(0, $execute['created']);
        $this->assertSame(0, $execute['updated']);
        $this->assertSame(1, $execute['skipped_duplicates']);

        $this->assertSame(1, DB::connection('import_test_setup')->table('employees')->count());
    }
}
