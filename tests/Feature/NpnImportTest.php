<?php

namespace Tests\Feature;

use App\Imports\NpnImport;
use App\Models\Npn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class NpnImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create([
            'email' => 'npn-import@test.com',
            'password' => 'password',
            'full_name' => 'NPN Import Tester',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function import(array $rows): NpnImport
    {
        $import = new NpnImport($this->user, validateHeaders: false);
        $import->collection(new Collection($rows));

        return $import;
    }

    /**
     * SAP ID dan barcode boleh sama untuk dua produk BOSnet yang berbeda.
     * Import tidak boleh menimpa produk pertama hanya karena kolom sekunder
     * itu cocok — dulu CSP4OP menghapus CSP4OK dari master.
     */
    public function test_import_keeps_distinct_bos_products_even_when_sap_and_barcode_match(): void
    {
        $import = $this->import([
            [
                'bosnetszproductid' => 'B-CSP4OK',
                'sapszproductid' => 'S-CSP4',
                'szbarcode' => 'BC-CSP4',
                'sznickname' => 'CSP4OK',
                'sznicknamenew' => 'CSP4OK NEW',
                'szshortdescription' => 'Deskripsi sama',
            ],
            [
                'bosnetszproductid' => 'B-CSP4OP',
                'sapszproductid' => 'S-CSP4',
                'szbarcode' => 'BC-CSP4',
                'sznickname' => 'CSP4OP',
                'sznicknamenew' => 'CSP4OP NEW',
                'szshortdescription' => 'Deskripsi sama',
            ],
        ]);

        $this->assertSame(2, $import->imported);
        $this->assertSame(0, $import->updated);
        $this->assertDatabaseCount('npn', 2);

        $this->assertDatabaseHas('npn', [
            'BOSnetszProductId' => 'B-CSP4OK',
            'szNickName' => 'CSP4OK',
            'SAPszProductId' => 'S-CSP4',
        ]);
        $this->assertDatabaseHas('npn', [
            'BOSnetszProductId' => 'B-CSP4OP',
            'szNickName' => 'CSP4OP',
            'SAPszProductId' => 'S-CSP4',
        ]);
    }

    /**
     * Spasi di ujung sel Excel tidak boleh membuat baris duplikat. Kode yang
     * sama harus tetap meng-update baris lama, bukan menambah baris baru.
     */
    public function test_import_trims_codes_and_updates_the_same_bos_product(): void
    {
        $existing = Npn::create([
            'BOSnetszProductId' => 'B-CSP4OK',
            'SAPszProductId' => 'S-OLD',
            'szBarcode' => 'BC-OLD',
            'szNickName' => 'CSP4OK LAMA',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
        ]);

        $import = $this->import([[
            'bosnetszproductid' => '  B-CSP4OK  ',
            'sapszproductid' => 'S-NEW',
            'szbarcode' => 'BC-NEW',
            'sznickname' => 'CSP4OK BARU',
        ]]);

        $this->assertSame(0, $import->imported);
        $this->assertSame(1, $import->updated);
        $this->assertDatabaseCount('npn', 1);
        $this->assertDatabaseHas('npn', [
            'id' => $existing->id,
            'BOSnetszProductId' => 'B-CSP4OK',
            'szNickName' => 'CSP4OK BARU',
            'SAPszProductId' => 'S-NEW',
        ]);
    }

    /**
     * Baris legacy yang belum punya BOS ID masih boleh dilengkapi lewat SAP ID
     * atau barcode. Ini menjaga data lama tetap termigrasi, bukan diduplikasi.
     */
    public function test_import_can_fill_missing_bos_id_on_a_legacy_row(): void
    {
        $legacy = Npn::create([
            'SAPszProductId' => 'S-LEGACY',
            'szBarcode' => 'BC-LEGACY',
            'szNickName' => 'PRODUK LEGACY',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
        ]);

        $import = $this->import([[
            'bosnetszproductid' => 'B-CSP4OK',
            'sapszproductid' => 'S-LEGACY',
            'szbarcode' => 'BC-LEGACY',
            'sznickname' => 'CSP4OK',
        ]]);

        $this->assertSame(0, $import->imported);
        $this->assertSame(1, $import->updated);
        $this->assertDatabaseCount('npn', 1);
        $this->assertDatabaseHas('npn', [
            'id' => $legacy->id,
            'BOSnetszProductId' => 'B-CSP4OK',
            'szNickName' => 'CSP4OK',
        ]);
    }

    public function test_import_rejects_file_without_the_required_headers(): void
    {
        $this->expectException(ValidationException::class);

        $import = new NpnImport($this->user);
        $import->collection(new Collection([[
            'bosnetszproductid' => 'B-HEADER',
        ]]));
    }

    public function test_import_clears_1970_sentinel_and_keeps_real_valid_end_date(): void
    {
        $legacy = Npn::create([
            'BOSnetszProductId' => 'B-DATE-OLD',
            'szNickName' => 'Produk Lama',
            'dtmValidEnd' => '1970-01-01 19:23:41',
        ]);

        $this->import([
            [
                'bosnetszproductid' => 'B-DATE-OLD',
                'dtmvalidend' => '1970-01-01 19:23:41',
            ],
            [
                'bosnetszproductid' => 'B-DATE-NEW',
                'sznickname' => 'Produk Baru',
                'dtmvalidend' => '2026-12-31',
            ],
        ]);

        $this->assertNull($legacy->fresh()->dtmValidEnd);
        $this->assertSame(
            '2026-12-31 00:00:00',
            Npn::where('BOSnetszProductId', 'B-DATE-NEW')->firstOrFail()->dtmValidEnd->toDateTimeString()
        );
    }

    public function test_import_derives_uom_conversion_and_preserves_existing_nickname_new(): void
    {
        $existing = Npn::create([
            'BOSnetszProductId' => 'B-CONVERSION',
            'szNickName' => 'Nama Lama',
            'szNickNameNew' => 'Nama Baru',
        ]);

        $this->import([[
            'bosnetszproductid' => 'B-CONVERSION',
            'bosnetdecuom' => '12',
            'sapdecuom' => '24',
        ]]);

        $fresh = $existing->fresh();
        $this->assertSame(12.0, (float) $fresh->decUomConversion1);
        $this->assertSame('Nama Baru', $fresh->szNickNameNew);
    }

    public function test_import_leaves_nickname_new_empty_for_a_new_product_when_file_has_no_value(): void
    {
        $this->import([[
            'bosnetszproductid' => 'B-NEW-NICK',
            'sznickname' => 'Nama Lama',
        ]]);

        $this->assertNull(
            Npn::where('BOSnetszProductId', 'B-NEW-NICK')->firstOrFail()->szNickNameNew
        );
    }

    public function test_import_rejects_an_overlong_barcode(): void
    {
        $this->expectException(ValidationException::class);

        $this->import([[
            'bosnetszproductid' => 'B-BARCODE',
            'szbarcode' => str_repeat('X', 101),
        ]]);
    }

    public function test_import_rejects_duplicate_bos_ids_inside_the_file(): void
    {
        $this->expectException(ValidationException::class);

        $this->import([
            ['bosnetszproductid' => 'B-DUPLICATE'],
            ['bosnetszproductid' => 'B-DUPLICATE'],
        ]);
    }

    public function test_import_only_reads_the_first_sheet(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('NPN30');
        $spreadsheet->getActiveSheet()->fromArray([
            ['bosnetszproductid', 'sznickname'],
            ['B-FIRST-SHEET', 'Produk Sheet Utama'],
        ]);

        $secondSheet = $spreadsheet->createSheet();
        $secondSheet->setTitle('PIVOT');
        $secondSheet->fromArray([
            ['bosnetszproductid', 'sznickname'],
            ['B-SECOND-SHEET', 'Produk Sheet Kedua'],
        ]);

        $path = sys_get_temp_dir().'/npn-import-'.uniqid('', true).'.xlsx';

        try {
            (new Xlsx($spreadsheet))->save($path);

            Excel::import(new NpnImport($this->user, validateHeaders: false), $path);
        } finally {
            @unlink($path);
        }

        $this->assertDatabaseHas('npn', ['BOSnetszProductId' => 'B-FIRST-SHEET']);
        $this->assertDatabaseMissing('npn', ['BOSnetszProductId' => 'B-SECOND-SHEET']);
        $this->assertDatabaseCount('npn', 1);
    }
}
