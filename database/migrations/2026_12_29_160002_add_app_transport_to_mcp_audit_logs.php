<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The assistant uses the tools AI connections use, and its requests are
     * kept in the same log. They come from the application itself, not over
     * HTTP or stdio (RFC 004, section 3).
     */
    public function up(): void
    {
        $this->allow(['http', 'stdio', 'app']);
    }

    public function down(): void
    {
        DB::table('mcp_audit_logs')->where('transport', 'app')->delete();

        $this->allow(['http', 'stdio']);
    }

    /**
     * The column is text with a check. PostgreSQL named it when the table
     * was made, and it is replaced. SQLite changes a check only by building
     * the table again, and the copy keeps the check of no column it is not
     * told about, so all four are stated.
     *
     * @param  list<string>  $transports
     */
    private function allow(array $transports): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            Schema::table('mcp_audit_logs', function (Blueprint $table) use ($transports) {
                $table->enum('transport', $transports)->change();
                $table->enum('kind', ['tool', 'prompt', 'resource'])->change();
                $table->enum('tier', ['read', 'draft'])->change();
                $table->enum('outcome', ['succeeded', 'refused', 'denied', 'failed'])->change();
            });

            return;
        }

        $list = implode(', ', array_map(fn (string $transport): string => "'{$transport}'", $transports));

        DB::statement('ALTER TABLE mcp_audit_logs DROP CONSTRAINT IF EXISTS mcp_audit_logs_transport_check');
        DB::statement("ALTER TABLE mcp_audit_logs ADD CONSTRAINT mcp_audit_logs_transport_check CHECK (transport IN ({$list}))");
    }
};
