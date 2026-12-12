<?php

use Database\Seeders\FeaturedDeveloperProjectsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddOmniyatDeyaarProjects extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('users', 'phone')) {
            DB::table('users')->where('phone', 'like', '%56 970 0771%')->update([
                'phone' => '+971 50 582 2180',
            ]);
        }
        if (Schema::hasColumn('users', 'whatsapp_no')) {
            DB::table('users')->where('whatsapp_no', 'like', '%569700771%')->update([
                'whatsapp_no' => '971505822180',
            ]);
        }

        if (app()->runningUnitTests()) {
            return;
        }

        (new FeaturedDeveloperProjectsSeeder())->run();
    }

    public function down()
    {
        $syncIds = [
            'omniyat-the-alba-residences',
            'omniyat-the-alba-resort-residences',
            'omniyat-orla-infinity',
            'omniyat-orla',
            'omniyat-vela',
            'omniyat-vela-viento',
            'omniyat-ava',
            'omniyat-one-at-palm-jumeirah',
            'deyaar-dwtn-residences',
            'deyaar-parkfive',
            'deyaar-aya',
            'deyaar-eleve',
            'deyaar-talia',
            'deyaar-mar-casa',
        ];

        $ids = DB::table('properties')
            ->where('sync_source', 'featured-project')
            ->whereIn('sync_id', $syncIds)
            ->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        DB::table('media')->where('reference_type', 'property')->whereIn('reference_id', $ids)->delete();
        DB::table('properties')->whereIn('id', $ids)->delete();
    }
}
