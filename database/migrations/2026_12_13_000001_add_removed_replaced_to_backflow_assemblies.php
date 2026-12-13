<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddRemovedReplacedToBackflowAssemblies extends Migration
{
    /**
     * Whether an assembly was removed or replaced, and when (ticket #9).
     *
     * @return void
     */
    public function up()
    {
        Schema::table('backflow_assemblies', function (Blueprint $table) {
            $table->string('r_or_r', 16)->nullable(); // 'removed' or 'replaced'
            $table->date('r_or_r_date')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('backflow_assemblies', function (Blueprint $table) {
            $table->dropColumn(['r_or_r', 'r_or_r_date']);
        });
    }
}
