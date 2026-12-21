<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Admin\Exports\Writer;

use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Exports\ExportException;
use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Exports\Writer\CsvExportWriter;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

/**
 * Class CsvExportWriterTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Admin\Exports\Writer
 */
class CsvExportWriterTest extends UnitTest {
	/** @var CsvExportWriter $writer */
	protected $writer;

	/** @var string $test_upload_dir */
	protected $test_upload_dir;

	protected const SUBFOLDER = 'abc123';

	/** @var array $original_upload_dir */
	protected $original_upload_dir;

	public function setUp(): void {
		parent::setUp();

		// Store original upload directory.
		$this->original_upload_dir = wp_upload_dir();

		// Create a test upload directory.
		$this->test_upload_dir = sys_get_temp_dir() . '/gla-test-uploads-' . uniqid();
		wp_mkdir_p( $this->test_upload_dir );

		// Override wp_upload_dir for testing.
		add_filter(
			'upload_dir',
			function ( $dirs ) {
				$dirs['basedir'] = $this->test_upload_dir;
				$dirs['baseurl'] = 'http://example.com/wp-content/uploads';
				$dirs['path']    = $this->test_upload_dir;
				$dirs['url']     = 'http://example.com/wp-content/uploads';
				return $dirs;
			}
		);

		// Initialize WP_Filesystem.
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . '/wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$this->writer = new CsvExportWriter();
	}

	public function tearDown(): void {
		// Clean up test files and directories.
		if ( is_dir( $this->test_upload_dir ) ) {
			global $wp_filesystem;
			if ( $wp_filesystem ) {
				$wp_filesystem->rmdir( $this->test_upload_dir, true );
			}
		}

		remove_all_filters( 'upload_dir' );

		parent::tearDown();
	}

	public function test_create_file_creates_export_directory() {
		$filename  = 'test-export';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$this->assertStringContainsString( 'gla-exports', $file_path );
		$this->assertStringContainsString( $filename . '.csv', $file_path );
		$this->assertFileExists( $file_path );
	}

	public function test_create_file_returns_existing_file_path() {
		$filename    = 'existing-export';
		$file_path_1 = $this->writer->create_file( $filename, self::SUBFOLDER );
		$file_path_2 = $this->writer->create_file( $filename, self::SUBFOLDER );

		$this->assertEquals( $file_path_1, $file_path_2 );
		$this->assertFileExists( $file_path_1 );
	}

	public function test_create_file_writes_into_subfolder() {
		$file_path = $this->writer->create_file( 'test-subfolder', self::SUBFOLDER );

		$this->assertEquals(
			$this->test_upload_dir . '/gla-exports/' . self::SUBFOLDER . '/test-subfolder.csv',
			$file_path
		);
		$this->assertFileExists( $file_path );
	}

	public function test_create_file_protects_export_directory_and_subfolder() {
		global $wp_filesystem;

		$this->writer->create_file( 'test-protection', self::SUBFOLDER );

		foreach ( [ '/gla-exports', '/gla-exports/' . self::SUBFOLDER ] as $dir ) {
			$index    = $this->test_upload_dir . $dir . '/index.html';
			$htaccess = $this->test_upload_dir . $dir . '/.htaccess';

			$this->assertFileExists( $index );
			$this->assertSame( '', $wp_filesystem->get_contents( $index ) );
			$this->assertFileExists( $htaccess );

			$rules = $wp_filesystem->get_contents( $htaccess );
			$this->assertStringContainsString( 'Require all denied', $rules );
			$this->assertStringContainsString( 'Deny from all', $rules );
		}
	}

	public function test_create_file_protects_existing_export_directory() {
		$export_dir = $this->test_upload_dir . '/gla-exports';
		wp_mkdir_p( $export_dir );

		$this->writer->create_file( 'test-backfill', self::SUBFOLDER );

		$this->assertFileExists( $export_dir . '/index.html' );
		$this->assertFileExists( $export_dir . '/.htaccess' );
	}

	public function test_create_file_keeps_existing_protection_files() {
		global $wp_filesystem;

		$export_dir = $this->test_upload_dir . '/gla-exports';
		wp_mkdir_p( $export_dir );
		$wp_filesystem->put_contents( $export_dir . '/.htaccess', 'custom rules' );

		$this->writer->create_file( 'test-idempotent', self::SUBFOLDER );
		$file_path = $this->writer->create_file( 'test-idempotent-2', self::SUBFOLDER );

		$this->assertFileExists( $file_path );
		$this->assertSame( 'custom rules', $wp_filesystem->get_contents( $export_dir . '/.htaccess' ) );
	}

	/**
	 * @dataProvider invalid_subfolders
	 *
	 * @param string $subfolder
	 */
	public function test_create_file_throws_exception_when_subfolder_invalid( string $subfolder ) {
		$this->expectException( ExportException::class );
		$this->expectExceptionMessage( 'Invalid export subfolder' );

		try {
			$this->writer->create_file( 'test-invalid-subfolder', $subfolder );
		} finally {
			$this->assertDirectoryDoesNotExist( $this->test_upload_dir . '/gla-exports' );
		}
	}

	public function invalid_subfolders(): array {
		return [
			'empty'          => [ '' ],
			'parent'         => [ '..' ],
			'traversal'      => [ '../abc123' ],
			'nested'         => [ 'abc/123' ],
			'uppercase'      => [ 'ABC123' ],
			'non-hex letter' => [ 'xyz' ],
		];
	}

	public function test_create_file_logs_error_when_protection_file_fails() {
		global $wp_filesystem;
		$original_fs = $wp_filesystem;

		$mock_fs = $this->createMock( \WP_Filesystem_Direct::class );
		$mock_fs->method( 'is_dir' )->willReturn( true );
		$mock_fs->method( 'exists' )->willReturn( false );
		$mock_fs->method( 'put_contents' )->willReturnCallback(
			function ( $file ) {
				return '.htaccess' !== basename( $file );
			}
		);
		$wp_filesystem = $mock_fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$logged = [];
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( &$logged ) {
				$logged[] = $message;
			}
		);

		try {
			( new CsvExportWriter() )->create_file( 'test', self::SUBFOLDER );
		} finally {
			$wp_filesystem = $original_fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			remove_all_actions( 'woocommerce_gla_error' );
		}

		// One failure each for gla-exports and the subfolder.
		$this->assertCount( 2, $logged );
		foreach ( $logged as $message ) {
			$this->assertStringContainsString( 'Failed to write export directory protection file', $message );
			$this->assertStringContainsString( '.htaccess', $message );
		}
	}

	public function test_create_file_throws_exception_when_wp_upload_dir_has_error() {
		// Override upload_dir to return an error.
		add_filter(
			'upload_dir',
			function ( $dirs ) {
				$dirs['error'] = 'Unable to create directory wp-content/uploads. Is its parent directory writable by the server?';
				return $dirs;
			},
			20
		);

		$this->expectException( ExportException::class );
		$this->expectExceptionMessage( 'Unable to create directory wp-content/uploads. Is its parent directory writable by the server?' );

		$this->writer->create_file( 'test', self::SUBFOLDER );
	}

	public function test_create_file_throws_exception_when_upload_directory_invalid() {
		// Override upload_dir to return invalid directory.
		add_filter(
			'upload_dir',
			function ( $dirs ) {
				$dirs['basedir'] = '';
				return $dirs;
			},
			20
		);

		$this->expectException( ExportException::class );
		$this->expectExceptionMessage( 'Unable to determine upload directory.' );

		$this->writer->create_file( 'test', self::SUBFOLDER );
	}

	public function test_create_file_throws_exception_when_directory_creation_fails() {
		// Create a mock filesystem that fails directory creation.
		global $wp_filesystem;
		$original_fs = $wp_filesystem;

		$mock_fs = $this->createMock( \WP_Filesystem_Direct::class );
		$mock_fs->method( 'is_dir' )->willReturn( false );
		$wp_filesystem = $mock_fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		// Create a new writer instance to use the mocked filesystem.
		$writer = new CsvExportWriter();

		$this->expectException( ExportException::class );
		$this->expectExceptionMessage( 'Failed to create export directory' );

		try {
			$writer->create_file( 'test', self::SUBFOLDER );
		} finally {
			$wp_filesystem = $original_fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	public function test_create_file_throws_exception_when_file_creation_fails() {
		// Create a mock filesystem that fails file creation.
		global $wp_filesystem;
		$original_fs = $wp_filesystem;

		$mock_fs = $this->createMock( \WP_Filesystem_Direct::class );
		$mock_fs->method( 'is_dir' )->willReturn( true );
		$mock_fs->method( 'exists' )->willReturn( false );
		$mock_fs->method( 'put_contents' )->willReturn( false );
		$wp_filesystem = $mock_fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		// Create a new writer instance to use the mocked filesystem.
		$writer = new CsvExportWriter();

		$this->expectException( ExportException::class );
		$this->expectExceptionMessage( 'Failed to create CSV file' );

		try {
			$writer->create_file( 'test', self::SUBFOLDER );
		} finally {
			$wp_filesystem = $original_fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	public function test_append_row_creates_header_when_file_empty() {
		$filename  = 'test-append-header';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$row = [
			'column1' => 'value1',
			'column2' => 'value2',
		];

		$this->writer->append_row( $file_path, $row );

		global $wp_filesystem;
		$content = $wp_filesystem->get_contents( $file_path );
		$this->assertStringContainsString( 'column1', $content );
		$this->assertStringContainsString( 'column2', $content );
		$this->assertStringContainsString( 'value1', $content );
		$this->assertStringContainsString( 'value2', $content );
	}

	public function test_append_row_appends_data_rows() {
		$filename  = 'test-append-rows';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$row1 = [
			'column1' => 'value1',
			'column2' => 'value2',
		];

		$row2 = [
			'column1' => 'value3',
			'column2' => 'value4',
		];

		$this->writer->append_row( $file_path, $row1 );
		$this->writer->append_row( $file_path, $row2 );

		global $wp_filesystem;
		$content = $wp_filesystem->get_contents( $file_path );
		$lines   = explode( "\n", trim( $content ) );

		// Should have header + 2 data rows.
		$this->assertCount( 3, $lines );
		$this->assertStringContainsString( 'value1', $lines[1] );
		$this->assertStringContainsString( 'value3', $lines[2] );
	}

	public function test_append_row_handles_html_entity_decoding() {
		$filename  = 'test-html-entities';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$row = [
			'column1' => '&amp;test',
			'column2' => '&quot;quoted&quot;',
			'column3' => '&lt;tag&gt;',
		];

		$this->writer->append_row( $file_path, $row );

		global $wp_filesystem;
		$content = $wp_filesystem->get_contents( $file_path );
		$this->assertStringContainsString( '&test', $content );
		$this->assertStringContainsString( '"quoted"', $content );
		$this->assertStringContainsString( '<tag>', $content );
	}

	public function test_append_row_handles_csv_escaping() {
		$filename  = 'test-csv-escaping';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$row = [
			'column1' => 'value with "quotes"',
			'column2' => 'value,with,commas',
			'column3' => "value\nwith\nnewlines",
		];

		$this->writer->append_row( $file_path, $row );

		$records = $this->read_csv_records( $file_path );

		$this->assertCount( 2, $records );
		$this->assertSame( [ 'column1', 'column2', 'column3' ], $records[0] );
		$this->assertSame(
			[ 'value with "quotes"', 'value,with,commas', 'value with newlines' ],
			$records[1]
		);
	}

	/**
	 * @dataProvider csv_cell_values
	 *
	 * @param string $value    Cell value passed to the writer.
	 * @param string $expected Cell value expected after reading the CSV back.
	 */
	public function test_append_row_writes_cell_that_reads_back_as_one_field( string $value, string $expected ) {
		$file_path = $this->writer->create_file( 'test-cell-round-trip', self::SUBFOLDER );

		$this->writer->append_row(
			$file_path,
			[
				'a' => 'x',
				'b' => $value,
				'c' => 'y',
			]
		);

		$records = $this->read_csv_records( $file_path );

		$this->assertCount( 2, $records, 'Expected a header and exactly one record.' );
		$this->assertSame( [ 'a', 'b', 'c' ], $records[0] );
		$this->assertCount( 3, $records[1] );
		$this->assertSame( 'x', $records[1][0] );
		$this->assertSame( $expected, $records[1][1] );
		$this->assertSame( 'y', $records[1][2] );
	}

	public function csv_cell_values(): array {
		return [
			'comma'                         => [ 'A,B', 'A,B' ],
			'double quote'                  => [ 'A"B', 'A"B' ],
			'backslash then quote'          => [ 'A\\"B', 'A\\"B' ],
			'backslash, quote and comma'    => [ 'A\\",B', 'A\\",B' ],
			'trailing backslash'            => [ 'A\\', 'A\\' ],
			'line feed entity'              => [ 'A&#10;B', 'A B' ],
			'carriage return and line feed' => [ "A\r\nB", 'A B' ],
			'tab'                           => [ "A\tB", 'A B' ],
			'null byte and delete'          => [ "A\0B\x7FC", 'A B C' ],
			'ampersand entity'              => [ 'A&amp;B', 'A&B' ],
			'quote entity and comma'        => [ 'A&quot;,B', 'A",B' ],
		];
	}

	/**
	 * Read a CSV file back with a strict RFC 4180 reader (no escape character).
	 *
	 * @param string $file_path Full path to the CSV file.
	 * @return array[] One array of fields per record.
	 */
	private function read_csv_records( string $file_path ): array {
		$records = [];
		$fp      = fopen( $file_path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		$record = fgetcsv( $fp, 0, ',', '"', '' );
		while ( false !== $record ) {
			$records[] = $record;
			$record    = fgetcsv( $fp, 0, ',', '"', '' );
		}

		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $records;
	}

	public function test_append_row_handles_empty_values() {
		$filename  = 'test-empty-values';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$row = [
			'column1' => 'value1',
			'column2' => '',
			'column3' => null,
		];

		$this->writer->append_row( $file_path, $row );

		global $wp_filesystem;
		$content = $wp_filesystem->get_contents( $file_path );
		$this->assertStringContainsString( 'value1', $content );
		// Empty values should still create CSV columns.
		$lines = explode( "\n", trim( $content ) );
		$this->assertCount( 2, $lines ); // Header + 1 data row.
	}

	public function test_append_row_handles_non_string_values() {
		$filename  = 'test-non-string-values';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$row = [
			'column1' => 123,
			'column2' => 45.67,
			'column3' => true,
		];

		$this->writer->append_row( $file_path, $row );

		global $wp_filesystem;
		$content = $wp_filesystem->get_contents( $file_path );
		$this->assertStringContainsString( '123', $content );
		$this->assertStringContainsString( '45.67', $content );
	}

	public function test_append_row_preserves_existing_content() {
		$filename  = 'test-preserve-content';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$row1 = [
			'col1' => 'val1',
			'col2' => 'val2',
		];

		$row2 = [
			'col1' => 'val3',
			'col2' => 'val4',
		];

		$this->writer->append_row( $file_path, $row1 );
		global $wp_filesystem;
		$content_after_first = $wp_filesystem->get_contents( $file_path );

		$this->writer->append_row( $file_path, $row2 );
		$content_after_second = $wp_filesystem->get_contents( $file_path );

		// Second append should include first row.
		$this->assertStringContainsString( 'val1', $content_after_second );
		$this->assertStringContainsString( 'val3', $content_after_second );
		$this->assertGreaterThan( strlen( $content_after_first ), strlen( $content_after_second ) );
	}

	public function test_append_row_handles_special_characters() {
		$filename  = 'test-special-chars';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$row = [
			'column1' => 'Test with émojis 🎉',
			'column2' => 'Unicode: 测试',
			'column3' => 'Symbols: ©®™',
		];

		$this->writer->append_row( $file_path, $row );

		global $wp_filesystem;
		$content = $wp_filesystem->get_contents( $file_path );
		$this->assertNotEmpty( $content );
		// Verify UTF-8 encoding is preserved.
		$this->assertEquals( 'UTF-8', mb_detect_encoding( $content, 'UTF-8', true ) );
	}

	public function test_get_file_size_returns_correct_size() {
		$filename  = 'test-file-size';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$row = [
			'column1' => 'value1',
			'column2' => 'value2',
		];

		$this->writer->append_row( $file_path, $row );

		$size = $this->writer->get_file_size( $file_path );

		$this->assertGreaterThan( 0, $size );
		$this->assertEquals( filesize( $file_path ), $size );
	}

	public function test_get_file_size_returns_zero_for_empty_file() {
		$filename  = 'test-empty-file-size';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$size = $this->writer->get_file_size( $file_path );

		$this->assertEquals( 0, $size );
	}

	public function test_get_file_size_returns_zero_for_nonexistent_file() {
		$fake_path = $this->test_upload_dir . '/gla-exports/nonexistent-file.csv';

		$size = $this->writer->get_file_size( $fake_path );

		$this->assertEquals( 0, $size );
	}

	public function test_delete_file_removes_file() {
		$filename  = 'test-delete-file';
		$file_path = $this->writer->create_file( $filename, self::SUBFOLDER );

		$this->assertFileExists( $file_path );

		$result = $this->writer->delete_file( $file_path );

		$this->assertTrue( $result );
		$this->assertFileDoesNotExist( $file_path );
	}

	public function test_delete_file_returns_false_for_nonexistent_file() {
		$fake_path = $this->test_upload_dir . '/gla-exports/nonexistent-file.csv';

		$result = $this->writer->delete_file( $fake_path );

		$this->assertFalse( $result );
	}

	public function test_get_export_dir_returns_export_folder_in_uploads() {
		$this->assertSame( $this->test_upload_dir . '/gla-exports', $this->writer->get_export_dir() );
	}

	public function test_list_export_files_returns_top_level_files_sorted() {
		global $wp_filesystem;

		$export_dir = $this->test_upload_dir . '/gla-exports';
		wp_mkdir_p( $export_dir . '/abc123' );
		$second = $export_dir . '/b-export.csv';
		$first  = $export_dir . '/a-export.csv';
		$wp_filesystem->put_contents( $second, '' );
		$wp_filesystem->put_contents( $first, '' );
		$wp_filesystem->put_contents( $this->test_upload_dir . '/gla-exports/abc123/nested.csv', '' );

		$this->assertSame( [ $first, $second ], $this->writer->list_export_files() );
	}

	public function test_list_export_files_returns_empty_when_export_folder_is_missing() {
		$this->assertSame( [], $this->writer->list_export_files() );
	}

	public function test_file_exists() {
		$file_path = $this->writer->create_file( 'test-exists', self::SUBFOLDER );

		$this->assertTrue( $this->writer->file_exists( $file_path ) );
		$this->assertFalse( $this->writer->file_exists( $this->test_upload_dir . '/gla-exports/missing.csv' ) );
	}

	public function test_move_file_moves_file_into_protected_subfolder() {
		global $wp_filesystem;

		$export_dir = $this->test_upload_dir . '/gla-exports';
		wp_mkdir_p( $export_dir );
		$legacy_file = $export_dir . '/test-move.csv';
		$wp_filesystem->put_contents( $legacy_file, "col\nval\n" );

		$file_path = $this->writer->move_file( $legacy_file, self::SUBFOLDER );

		$this->assertEquals( $export_dir . '/' . self::SUBFOLDER . '/test-move.csv', $file_path );
		$this->assertFileDoesNotExist( $legacy_file );
		$this->assertSame( "col\nval\n", $wp_filesystem->get_contents( $file_path ) );
		$this->assertFileExists( $export_dir . '/' . self::SUBFOLDER . '/.htaccess' );
		$this->assertFileExists( $export_dir . '/' . self::SUBFOLDER . '/index.html' );
	}

	public function test_move_file_returns_subfolder_path_when_file_missing() {
		$missing_file = $this->test_upload_dir . '/gla-exports/test-missing.csv';

		$file_path = $this->writer->move_file( $missing_file, self::SUBFOLDER );

		$this->assertEquals( $this->test_upload_dir . '/gla-exports/' . self::SUBFOLDER . '/test-missing.csv', $file_path );
		$this->assertFileDoesNotExist( $file_path );
	}

	public function test_move_file_throws_exception_when_move_fails() {
		global $wp_filesystem;
		$original_fs = $wp_filesystem;

		$mock_fs = $this->createMock( \WP_Filesystem_Direct::class );
		$mock_fs->method( 'is_dir' )->willReturn( true );
		$mock_fs->method( 'exists' )->willReturn( true );
		$mock_fs->method( 'move' )->willReturn( false );
		$wp_filesystem = $mock_fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$writer = new CsvExportWriter();

		$this->expectException( ExportException::class );
		$this->expectExceptionMessage( 'Failed to move CSV file' );

		try {
			$writer->move_file( $this->test_upload_dir . '/gla-exports/test.csv', self::SUBFOLDER );
		} finally {
			$wp_filesystem = $original_fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	public function test_delete_directory_removes_subfolder_and_keeps_export_directory() {
		$file_path = $this->writer->create_file( 'test-delete-directory', self::SUBFOLDER );

		$result = $this->writer->delete_directory( self::SUBFOLDER );

		$this->assertTrue( $result );
		$this->assertDirectoryDoesNotExist( dirname( $file_path ) );
		$this->assertFileExists( $this->test_upload_dir . '/gla-exports/.htaccess' );
	}

	public function test_delete_directory_returns_false_for_missing_subfolder() {
		$this->assertFalse( $this->writer->delete_directory( self::SUBFOLDER ) );
	}

	public function test_delete_directory_returns_false_for_invalid_subfolder() {
		$file_path = $this->writer->create_file( 'test-delete-invalid', self::SUBFOLDER );

		$this->assertFalse( $this->writer->delete_directory( '' ) );
		$this->assertFalse( $this->writer->delete_directory( '..' ) );
		$this->assertFileExists( $file_path );
	}
}
