<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->enum("marital_status",["married","single"])->default("single")->after("gender");
            $table->string("emergency_contact_name")->after("marital_status")->nullable();
            $table->string("emergency_contact_number")->after("emergency_contact_name")->nullable();
            $table->string("emergency_contact_relationship")->after("emergency_contact_number")->nullable();
            $table->enum("employment_type",["internship","contract","part-time","permanent"])->after("emergency_contact_relationship")->after("emergency_contact_number")->default("permanent");
            $table->string("probation_period")->nullable()->after("employment_type");
          /*
            $table->enum("shift",["morning","evening","night"])->default("morning");
*/
               
            $table->time('reporting_time')->nullable();
            $table->string('status')->default('active')->change();
        });
        DB::table('employees')->where('status', '1')->update(['status' => 'active']);
        DB::table('employees')->where('status', '0')->update(['status' => 'suspended']);
        Schema::table('employees', function (Blueprint $table) {
            $table->enum('status', ['retired', 'terminated', 'active', 'suspended'])
                ->default('active')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            //
        });
    }
};
