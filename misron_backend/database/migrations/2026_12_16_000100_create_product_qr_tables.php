<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Smart QR POS: permanent QR identities for products and variations, and the log of what was done with them.
 *
 * Independent of the barcode tables (`barcodes`, `products.barcode`), which are not touched. A QR carries only its random token;
 * the product, price and stock are always looked up on the server when it is scanned.
 *
 *  product_qr_codes
 *    product_id  products.id            variant_id  product_stocks.id (null = the product has a single stock row)
 *    qr_token    random, unique, permanent
 *    qr_type     product (default) | individual_unit (optional, one QR per physical unit; see unit_code)
 *    scope_key   "p{product}:{variant|0}" for product-level QR codes, NULL for unit QR codes. Its unique index makes a duplicate
 *                product QR impossible even if two requests race.
 *  product_qr_logs: generation, printing and status changes (the audit and print history).
 *
 * Foreign keys are created when both tables are InnoDB. On a database that still has MyISAM product tables a foreign key is
 * impossible, so the indexes are created and the service layer checks existence.
 */
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('product_qr_codes')) {
            Schema::create('product_qr_codes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->integer('product_id');
                $table->integer('variant_id')->nullable();
                $table->string('qr_token', 40)->unique();
                $table->enum('qr_type', ['product', 'individual_unit'])->default('product');
                $table->string('unit_code', 64)->nullable()->unique();
                $table->string('scope_key', 40)->nullable()->unique();
                $table->enum('status', ['active', 'disabled'])->default('active');
                $table->unsignedInteger('generated_by')->nullable();
                $table->unsignedInteger('print_count')->default(0);
                $table->timestamp('last_printed_at')->nullable();
                $table->timestamps();

                $table->index(['product_id', 'variant_id'], 'product_qr_codes_product_variant_index');
                $table->index('status', 'product_qr_codes_status_index');
            });
        }

        if (!Schema::hasTable('product_qr_logs')) {
            Schema::create('product_qr_logs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('product_qr_code_id')->nullable();
                $table->unsignedInteger('user_id')->nullable();
                $table->string('action', 30);
                $table->unsignedInteger('copies')->nullable();
                $table->text('meta')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index('product_qr_code_id', 'product_qr_logs_code_index');
                $table->index(['action', 'created_at'], 'product_qr_logs_action_index');
                $table->index('user_id', 'product_qr_logs_user_index');
            });
        }

        $this->addForeignKeys();
    }

    private function addForeignKeys(): void
    {
        $innodb = function (string $table): bool {
            $row = DB::selectOne('SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);

            return $row && strtoupper((string) $row->e) === 'INNODB';
        };
        $have = fn (string $table, string $name): bool => (bool) DB::selectOne(
            'SELECT 1 AS x FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            [$table, $name]
        );

        if ($innodb('product_qr_codes')) {
            try {
                if ($innodb('products') && !$have('product_qr_codes', 'product_qr_codes_product_fk')) {
                    DB::statement('ALTER TABLE product_qr_codes ADD CONSTRAINT product_qr_codes_product_fk FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
                }
                if ($innodb('product_stocks') && !$have('product_qr_codes', 'product_qr_codes_variant_fk')) {
                    DB::statement('ALTER TABLE product_qr_codes ADD CONSTRAINT product_qr_codes_variant_fk FOREIGN KEY (variant_id) REFERENCES product_stocks (id) ON DELETE CASCADE');
                }
                if ($innodb('users') && !$have('product_qr_codes', 'product_qr_codes_user_fk')) {
                    DB::statement('ALTER TABLE product_qr_codes ADD CONSTRAINT product_qr_codes_user_fk FOREIGN KEY (generated_by) REFERENCES users (id) ON DELETE SET NULL');
                }
                if ($innodb('product_qr_logs') && !$have('product_qr_logs', 'product_qr_logs_code_fk')) {
                    DB::statement('ALTER TABLE product_qr_logs ADD CONSTRAINT product_qr_logs_code_fk FOREIGN KEY (product_qr_code_id) REFERENCES product_qr_codes (id) ON DELETE SET NULL');
                }
            } catch (\Throwable $e) {
                // Indexes are already in place; the service layer enforces the links where the engine cannot.
                report($e);
            }
        }
    }

    public function down()
    {
        Schema::dropIfExists('product_qr_logs');
        Schema::dropIfExists('product_qr_codes');
    }
};
