<?php

namespace Database\Seeders;

use App\Models\Amenities;
use App\Models\Developer;
use App\Models\Property;
use App\Models\User;
use App\Models\media;
use GuzzleHttp\Client;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FeaturedDeveloperProjectsSeeder extends Seeder
{
    public function ensure(array $slugs)
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('properties', 'sync_source')) {
            return;
        }

        $wanted = [];
        foreach ($this->projects() as $project) {
            if (in_array($project['developer'], $slugs, true)) {
                $wanted[] = $project['id'];
            }
        }
        if (!$wanted) {
            return;
        }

        $have = Property::where('sync_source', 'featured-project')->whereIn('sync_id', $wanted)->count();
        if ($have >= count($wanted)) {
            return;
        }

        $this->run($slugs);
    }

    public function run(?array $only = null)
    {
        $agentId = optional(
            User::where('email', 'graeme@eliteevolutionrealestate.ae')->first()
                ?: User::where('status', 'active')->where('is_agent', true)->first()
                ?: User::query()->orderBy('id')->first()
        )->id;

        $developerSlugs = $only ?: ['damac', 'binghatti', 'emaar', 'nakheel', 'omniyat', 'deyaar'];
        $developers = Developer::whereIn('slug', $developerSlugs)
            ->get()
            ->keyBy('slug');

        $this->describeDevelopers($developers);

        foreach ($this->projects() as $index => $project) {
            if ($only && !in_array($project['developer'], $only, true)) {
                continue;
            }
            $developer = $developers->get($project['developer']);
            if (!$developer) {
                $this->command && $this->command->warn('Skipped '.$project['title'].': developer '.$project['developer'].' is missing.');
                continue;
            }

            $property = Property::where('sync_source', 'featured-project')
                ->where('sync_id', $project['id'])
                ->first() ?: new Property();

            $property->sync_source = 'featured-project';
            $property->sync_id = $project['id'];
            $property->status = 1;
            $property->user_id = $property->user_id ?: $agentId;
            $property->developer_id = $developer->id;
            $property->reference_no = $property->reference_no ?: ('FP-'.strtoupper(str_replace('-', '', $project['id'])));
            $property->title = $project['title'];
            $property->slug = $project['id'];
            $property->description = $project['description'];
            $property->land_type = 'residential';
            $property->type = 'sale';
            $property->property_type = $project['property_type'];
            $completion = $project['completion_status'] ?? 'Off-plan';
            $state = $project['state'] ?? 'Dubai';
            $location = $project['location'] ?? ($project['community'].', '.$state);
            $property->completion_status = $completion;
            $property->handover_date = $project['handover'] ?? null;
            $property->layout_type = $project['units'] ?? null;
            $property->size = $project['size'] ?? null;
            $property->price = $project['price'] ?? null;
            $property->country = $project['country'] ?? 'United Arab Emirates';
            $property->state = $state;
            $property->community = $project['community'];
            $property->building = $project['title'];
            $property->location = $location;
            $property->completesearch = $location;
            $property->is_verified = false;
            $property->is_new_project = array_key_exists('is_new_project', $project)
                ? (bool) $project['is_new_project']
                : true;
            $property->meta_title = $project['title'].' by '.$developer->name.' | Elite Evolution';
            $property->meta_description = Str::limit($project['description'], 160, '');
            $property->meta_tag = $developer->name.', '.$project['community'].', '.($completion === 'Ready' ? 'ready' : 'off-plan').', '.$state;
            $property->save();
            Property::where('id', $property->id)->update([
                'created_at' => now()->subSeconds($index),
            ]);

            $image = $this->storeImage($project['id'], $project['image']);
            if ($image) {
                media::updateOrCreate(
                    [
                        'reference_id' => $property->id,
                        'reference_type' => 'property',
                        'caption' => 'featured',
                    ],
                    ['image' => $image]
                );
            } elseif ($this->command) {
                $this->command->warn('No image saved for '.$project['title']);
            }

            $this->applyDetails($property);
        }
    }

    private function applyDetails(Property $property)
    {
        $detail = $this->details()[$property->sync_id] ?? null;
        if (!$detail) {
            return;
        }

        $amenityIds = [];
        foreach ($detail['amenities'] ?? [] as $title) {
            $title = trim($title);
            if ($title === '') {
                continue;
            }
            $amenity = Amenities::firstOrCreate(['title' => $title]);
            $amenityIds[] = (string) $amenity->id;
        }
        if ($amenityIds) {
            DB::table('properties')->where('id', $property->id)->update([
                'amenities' => json_encode(array_values(array_unique($amenityIds))),
            ]);
        }

        media::where('reference_id', $property->id)
            ->where('reference_type', 'property')
            ->where('caption', 'like', 'gallery-%')
            ->delete();

        foreach ($detail['images'] ?? [] as $index => $relative) {
            if (!is_file(public_path('images/media/'.$relative))) {
                continue;
            }
            media::create([
                'reference_id' => $property->id,
                'reference_type' => 'property',
                'caption' => 'gallery-'.($index + 1),
                'image' => $relative,
            ]);
        }
    }

    private function details()
    {
        static $details;
        if ($details === null) {
            $path = database_path('seeders/data/featured_project_details.json');
            $details = is_file($path) ? json_decode(file_get_contents($path), true) : [];
        }

        return $details;
    }

    private function storeImage($syncId, $url)
    {
        $directory = public_path('images/media/featured');
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $existing = glob($directory.'/'.$syncId.'.*');
        if ($existing && is_file($existing[0]) && filesize($existing[0]) > 1000) {
            return 'featured/'.basename($existing[0]);
        }

        try {
            $response = (new Client([
                'timeout' => 45,
                'http_errors' => false,
                'headers' => ['User-Agent' => 'Mozilla/5.0'],
            ]))->get($url);
        } catch (\Throwable $exception) {
            return null;
        }

        $body = (string) $response->getBody();
        if ($response->getStatusCode() >= 400 || strlen($body) < 1000) {
            return null;
        }

        $extension = 'jpg';
        if (substr($body, 0, 8) === "\x89PNG\r\n\x1a\n") {
            $extension = 'png';
        } elseif (substr($body, 0, 4) === 'RIFF') {
            $extension = 'webp';
        }

        $relative = 'featured/'.$syncId.'.'.$extension;
        file_put_contents($directory.'/'.$syncId.'.'.$extension, $body);

        return $relative;
    }

    private function projects()
    {
        $projects = array_merge(
            $this->damac(),
            $this->binghatti(),
            $this->emaar(),
            $this->nakheel(),
            $this->omniyat(),
            $this->deyaar()
        );

        return $projects;
    }

    private function damac()
    {
        return [
            $this->row('damac', 'damac-sorrento', 'Sorrento', 'DAMAC Lagoons', 'Apartment', 680000, 'Studios and 1 bedroom apartments', null, null,
                'Sorrento is DAMAC’s studio and one-bedroom collection inside DAMAC Lagoons. Launch pricing starts from AED 680,000 on a 50/50 payment plan. Ask us which lagoon-facing units are still open.',
                'https://images.ctfassets.net/zoq5l15g49wj/01zrOyPuujR4Kv8KDuDmnD/d1b0b4cc1b4c0802aaf2e671f641de29/DAMAC_Lagoon_Views_Sorrento-Homepage_Hero_9x16.jpg'),
            $this->row('damac', 'damac-islands-2', 'DAMAC Islands 2', 'Dubailand', 'Villa', 2990000, '4 and 5 bedroom villas and townhouses', 'Q2 2030', 'Up to 3,159 sq.ft',
                'DAMAC Islands 2 is a waterfront villa and townhouse community in Dubailand, planned around eight tropical island districts. Prices start from AED 2,990,000, with handover quoted from Q2 2030.',
                'https://images.ctfassets.net/zoq5l15g49wj/6KZ7kQxb0ZPzNJEvYLXEO9/c0b6f1ffbcdc3693387e95301ce88045/DAMAC_Islands_2-Homepage_Hero_9x16.jpg'),
            $this->row('damac', 'damac-azure-2', 'Azure 2', 'Dubai Investment Park', 'Apartment', null, '1 and 2 bedroom apartments', 'Q1 2029', 'Up to 1,512 sq.ft',
                'Azure 2 is an apartment cluster in DAMAC Riverside at Dubai Investment Park. DAMAC is releasing one and two bedroom homes, with handover quoted for Q1 2029. Ask us for the current launch price.',
                'https://images.ctfassets.net/zoq5l15g49wj/9KdIztI3bv5N3ndJeRxvy/d6295383558a89716f2c671edffe8d5b/703270586-653x685-en.jpg'),
            $this->row('damac', 'damac-chelsea-residences', 'Chelsea Residences', 'Dubai Maritime City', 'Apartment', null, '1, 2 and 3 bedroom apartments', null, null,
                'Chelsea Residences is DAMAC’s Chelsea Football Club address in Dubai Maritime City, with more than 1,400 sea-view apartments. Ask us for the latest release price and payment schedule.',
                'https://images.ctfassets.net/zoq5l15g49wj/6yEN3dxHhcEXWPV4ZGIVFE/a7ffe7ba706485f98bbff7d6c9537849/Chelsea_Residences-Homepage_Hero_9x16.jpg'),
            $this->row('damac', 'damac-safa-gate', 'Safa Gate', 'Sheikh Zayed Road', 'Apartment', null, '1, 2 and 3 bedroom apartments', 'Q4 2029', 'Up to 3,145 sq.ft',
                'Safa Gate is a DAMAC tower on Sheikh Zayed Road, beside Safa Park. One to three bedroom apartments are planned, with handover quoted for Q4 2029.',
                'https://images.ctfassets.net/zoq5l15g49wj/5sBfkGZYp1LddKfIlkMUBy/d942ef42a83769da01112e0ec7fde267/en_2.jpg'),
            $this->row('damac', 'damac-couture-by-cavalli', 'Couture by Cavalli', 'Dubai Canal', 'Apartment', null, '3 to 5 bedroom apartments and 6 bedroom penthouses', 'Q2 2027', null,
                'Couture by Cavalli is DAMAC’s Roberto Cavalli tower on Dubai Canal at Safa Park. The release covers three to five bedroom apartments and six bedroom penthouses, with handover quoted for Q2 2027 and a 60/40 payment plan.',
                'https://images.ctfassets.net/zoq5l15g49wj/TAU2Aps7xVGuiOlk6aUmo/8dfabceb4522b6196c7e0f77cab5d669/ProjectPage-653x685-EN.jpg'),
        ];
    }

    private function binghatti()
    {
        $rows = [
            ['binghatti-starfall', 'Binghatti Starfall', 'Al Jaddaf', 759999, 'Studio, 1 and 2 bedroom', 'Apartment', 'binghatti-starfall-hero-banner.webp'],
            ['binghatti-spectre', 'Binghatti Spectre', 'Al Jaddaf', 774999, 'Studio, 1, 2 and 3 bedroom', 'Apartment', 'binghatti-spectre-new-hero-banner.webp'],
            ['binghatti-wraith', 'Binghatti Wraith', 'Al Jaddaf', 799999, 'Studio, 1, 2 and 3 bedroom', 'Apartment', 'binghatti-wraith-hero-banner-new.webp'],
            ['binghatti-tilal', 'Tilal Binghatti', 'Academic City', 4200000, '4, 5, 6 and 7 bedroom', 'Villa', 'tilal-binghatti-hero-banner.webp'],
            ['binghatti-etherea', 'Binghatti Etherea', 'Jumeirah Village Circle', 764999, 'Studio, 1 and 2 bedroom', 'Apartment', 'binghatti-etheria-hero-banner.webp'],
            ['binghatti-luxuria', 'Binghatti Luxuria', 'Jumeirah Village Triangle', 766999, 'Studio, 1 and 2 bedroom', 'Apartment', 'binghatti-luxuria-hero-banner.webp'],
            ['binghatti-skyflame', 'Binghatti Skyflame', 'Majan', 585000, 'Studio, 1 and 2 bedroom', 'Apartment', 'binghatti-skyflame-hero-banner.webp'],
            ['binghatti-cullinan', 'Binghatti Cullinan', 'Al Jaddaf', 819999, 'Studio, 1, 2 and 3 bedroom', 'Apartment', 'binghatti-cullinan-hero-banner.webp'],
            ['binghatti-skyterraces', 'Binghatti Skyterraces', 'Motor City', 774999, 'Studio, 1, 2 and 3 bedroom', 'Apartment', 'binghatti-skyterraces-hero-banner.webp'],
            ['binghatti-vintage', 'Binghatti Vintage', 'Majan', 674999, 'Studio, 1 and 2 bedroom', 'Apartment', 'binghatti-vintage-hero-banner.webp'],
            ['binghatti-titania', 'Binghatti Titania', 'Majan', 679999, 'Studio, 1 and 2 bedroom', 'Apartment', 'binghatti-titania-hero-banner-1.webp'],
            ['binghatti-hillcrest', 'Binghatti Hillcrest', 'Arjan', 799999, 'Studio, 1 and 2 bedroom', 'Apartment', 'binghatti-hillcrest-hero-banner.webp'],
            ['binghatti-hillviews', 'Binghatti Hillviews', 'Dubai Science Park', 800000, 'Studio, 1 and 2 bedroom', 'Apartment', 'hillviews_horizontal.jpg'],
            ['binghatti-ghost', 'Binghatti Ghost', 'Al Jaddaf', 830000, 'Studio, 1, 2 and 3 bedroom', 'Apartment', 'ghost_horizontal.jpg'],
            ['binghatti-skyblade', 'Binghatti Skyblade', 'Downtown Dubai', 1674999, 'Studio, 1, 2 and 3 bedroom', 'Apartment', 'binghatti-skyblade-hero-banner.webp'],
            ['binghatti-flare', 'Binghatti Flare', 'Jumeirah Village Triangle', 800000, 'Studio, 1, 2, 3 and 4 bedroom', 'Apartment', 'binghatti-flare-hero-banner-new.webp'],
            ['binghatti-moonlight', 'Binghatti Moonlight', 'Al Jaddaf', 1429999, '1, 2 and 3 bedroom', 'Apartment', 'binghatti-moonlight-hero-banner-new.webp'],
            ['binghatti-circle', 'Binghatti Circle', 'Jumeirah Village Circle', 674999, 'Studio, 1, 2 and 3 bedroom', 'Apartment', 'binghatti-circle-hero-banner-new.webp'],
            ['binghatti-twilight', 'Binghatti Twilight', 'Al Jaddaf', 1299000, '1, 2 and 3 bedroom', 'Apartment', 'binghatti-twilight-hero-banner.webp'],
            ['binghatti-aquarise', 'Binghatti Aquarise', 'Business Bay', 999999, 'Studio, 1, 2, 3 and 4 bedroom', 'Apartment', 'aquarise-horizontal.webp'],
            ['binghatti-starlight', 'Binghatti Starlight', 'Al Jaddaf', 850000, 'Studio, 1 and 2 bedroom', 'Apartment', 'starlight_horizontal.jpg'],
            ['binghatti-skyhall', 'Binghatti Skyhall', 'Business Bay', 985000, 'Studio and 1 bedroom', 'Apartment', 'binghatti-skyhall-hero-banner.webp'],
            ['binghatti-amberhall', 'Binghatti Amberhall', 'Jumeirah Village Circle', 1000000, 'Studio, 1 and 2 bedroom', 'Apartment', 'binghatti-amberhall-hero-banner.webp'],
            ['binghatti-hillside', 'Binghatti Hillside', 'Dubai Science Park', 774999, 'Studio and 1 bedroom', 'Apartment', 'binghatti-hillside-hero-banner-new.webp'],
            ['binghatti-haven', 'Binghatti Haven', 'Dubai Sports City', 715000, 'Studio, 1, 2 and 3 bedroom', 'Apartment', 'haven_horizontal.jpg'],
            ['binghatti-ruby', 'Binghatti Ruby', 'Jumeirah Village Circle', 700000, 'Studio, 1 and 2 bedroom', 'Apartment', 'ruby_horizontal.jpg'],
            ['binghatti-elite', 'Binghatti Elite', 'Dubai Production City', 600000, 'Studio and 1 bedroom', 'Apartment', 'elite_horizontal.jpg'],
            ['binghatti-skyrise', 'Binghatti Skyrise', 'Business Bay', 1050000, 'Studio, 1, 2 and 3 bedroom', 'Apartment', 'skyrise_horizontal.jpg'],
            ['binghatti-grove', 'Binghatti Grove', 'Jumeirah Village Circle', 1200000, '1, 2 and 3 bedroom', 'Apartment', 'grove_horizontal.jpg'],
            ['binghatti-dawn', 'Dawn by Binghatti', 'Jumeirah Village Circle', 750000, 'Studio, 1 and 2 bedroom', 'Apartment', 'dawn_horizontal.jpg'],
            ['binghatti-ivory', 'Binghatti Ivory', 'Al Jaddaf', 830000, 'Studio, 1 and 2 bedroom', 'Apartment', 'ivory_horizontal.jpg'],
            ['binghatti-dusk', 'Binghatti Dusk', 'Jumeirah Village Circle', 750000, 'Studio and 1 bedroom', 'Apartment', 'dusk_horizontal.jpg'],
            ['binghatti-royale', 'Binghatti Royale', 'Jumeirah Village Circle', 1200000, '1, 2 and 3 bedroom', 'Apartment', 'royale_horizontal.jpg'],
            ['binghatti-pinnacle', 'Binghatti Pinnacle', 'Al Jaddaf', 1449999, '1, 2 and 3 bedroom', 'Apartment', 'binghatti-pinnacle-hero-banner.webp'],
            ['one-by-binghatti', 'One by Binghatti', 'Business Bay', 2000000, 'Studio, 1, 2, 3 and 4 bedroom', 'Apartment', 'obb_horizontal.jpg'],
            ['binghatti-aurora', 'Binghatti Aurora', 'Jumeirah Village Circle', 700000, 'Studio, 1 and 2 bedroom', 'Apartment', 'aurora_horizontal.jpg'],
            ['binghatti-phoenix', 'Binghatti Phoenix', 'Jumeirah Village Circle', 700000, 'Studio, 1 and 2 bedroom', 'Apartment', 'phoenix_horizontal.jpg'],
            ['binghatti-hills', 'Binghatti Hills', 'Dubai Science Park', 800000, 'Studio, 1 and 2 bedroom', 'Apartment', 'binghatti-hills.webp'],
            ['mercedes-benz-places-binghatti-city', 'Mercedes-Benz Places | Binghatti City', 'Nad Al Sheba', 1599999, 'Studio to 5 bedroom', 'Apartment', 'mbp-bc-hero-banner.webp'],
            ['mercedes-benz-places-binghatti', 'Mercedes-Benz Places | Binghatti', 'Downtown Dubai', 11299999, '2, 3 and 4 bedroom', 'Apartment', 'mercedes-benz-places-branded-project.webp'],
            ['burj-binghatti-jacob-co', 'Burj Binghatti Jacob & Co Residences', 'Business Bay', 13999999, '2, 3 and 4 bedroom', 'Apartment', 'burj-binghatti-jacob-co-residences-branded-project.webp'],
            ['bugatti-residences-binghatti', 'Bugatti Residences by Binghatti', 'Business Bay', 36600000, '3, 4 and 5 bedroom apartments and penthouses', 'Apartment', 'bugatti-residences-by-binghatti-branded-project.webp'],
        ];

        $projects = [];
        foreach ($rows as $row) {
            $projects[] = $this->row(
                'binghatti',
                $row[0],
                $row[1],
                $row[2],
                $row[5],
                $row[3],
                $row[4],
                null,
                null,
                $row[1].' is an off-plan Binghatti project in '.$row[2].'. Published starting prices begin at AED '.number_format($row[3]).' for '.$row[4].' homes. Ask us which units and payment plans are open.',
                'https://binghattiweb.imgix.net/'.$row[6].'?auto=format,compress&q=70&w=1600&fit=max'
            );
        }

        return $projects;
    }

    private function emaar()
    {
        return [
            $this->row('emaar', 'emaar-rosewater', 'Rosewater', 'Dubai Creek Harbour', 'Apartment', null, '1 to 4 bedroom apartments', null, null,
                'Rosewater is Emaar’s apartment cluster at Creek Beach in Dubai Creek Harbour, with homes arranged around an inner plaza a short walk from the beach. Ask us for the current release price.',
                'https://cdn.prod.website-files.com/67fe61c09dc21807f91c90fc/6a61ba1f51888e1a3fbeae6a_ROSEWATER_CREEK_BEACH_EMAAR_2.jpg'),
            $this->row('emaar', 'emaar-elvira', 'Elvira', 'Dubai Hills Estate', 'Townhouse', 1200000, '1 to 3 bedroom', null, null,
                'Elvira is an Emaar release in Dubai Hills Estate. Published pricing starts from AED 1,200,000 for one to three bedroom homes.',
                'https://cdn.prod.website-files.com/67fe61c09dc21807f91c90fc/6a61ba1d4199f365847eb7f4_DHE_ELVIRA_RENDERS3.jpg'),
            $this->row('emaar', 'emaar-address-villas-tierra', 'Address Villas Tierra', 'The Oasis', 'Villa', 13160000, '4 to 6 bedroom villas', null, null,
                'Address Villas Tierra is an Address-branded villa release in The Oasis by Emaar. Published pricing starts from AED 13,160,000 for four to six bedroom villas.',
                'https://cdn.prod.website-files.com/67fe61c09dc21807f91c90fc/6a61ba1e5a6755245efaa5f2_ADDRESS_VILLAS_TIERRA_TS_BR9.jpg'),
            $this->row('emaar', 'emaar-park-horizon', 'Park Horizon', 'Dubai Hills Estate', 'Apartment', 1320000, '1 to 3 bedroom apartments', null, null,
                'Park Horizon is an Emaar apartment release in Dubai Hills Estate. The current published starting price is AED 1,320,000.',
                'https://cdn.prod.website-files.com/67fe61c09dc21807f91c90fc/6a61ba1d5a6755245efaa5b4_PARK_HORIZON_DHE_RENDERS5.jpg'),
            $this->row('emaar', 'emaar-the-heights', 'The Heights', 'The Heights', 'Villa', null, '4 bedroom homes', null, null,
                'The Heights is an Emaar villa community. The current phase includes four bedroom homes. Ask us for the release price and which plots are still available.',
                'https://cdn.prod.website-files.com/67fe61c09dc21807f91c90fc/6a61ba1d51888e1a3fbeae1f_THE_HEIGHTS_4br_type_c_back_the_heights_3D_render_by_VV.jpg'),
            $this->row('emaar', 'emaar-golf-lane', 'Golf Lane', 'Emaar South', 'Townhouse', null, 'Golf-facing homes', null, null,
                'Golf Lane is an Emaar South collection set along the golf course. Ask us for the current unit mix, price and handover.',
                'https://cdn.prod.website-files.com/67fe61c09dc21807f91c90fc/6a60a73b189100d6493c53fe_BRANDED%20IMAGES3.jpg'),
            $this->row('emaar', 'emaar-mareva', 'Mareva', 'The Oasis', 'Villa', null, '4 to 6 bedroom villas', null, null,
                'Mareva is a villa collection in The Oasis by Emaar, with four to six bedroom homes. Ask us for the current starting price.',
                'https://cdn.prod.website-files.com/67fe61c09dc21807f91c90fc/6a61ba1d83fdca4fd1cd3ca3_MAREVA_OASIS_BR.jpg'),
            $this->row('emaar', 'emaar-palace-residences-north', 'Palace Residences North', 'Dubai Creek Harbour', 'Apartment', 1230000, '1 to 3 bedroom apartments', null, null,
                'Palace Residences North is Emaar’s Palace apartment release in Dubai Creek Harbour. Published pricing starts from AED 1,230,000 for one to three bedroom homes.',
                'https://cdn.prod.website-files.com/67fe61c09dc21807f91c90fc/6a61ba1e9a4570eb40285541_PALACE_RESIDENCES_NORTH_DCH_RENDERS1jpg.jpg'),
        ];
    }

    private function nakheel()
    {
        return [
            $this->row('nakheel', 'nakheel-palm-central', 'Palm Central Private Residences', 'Palm Jumeirah', 'Apartment', null, 'Resort-style apartments', null, null,
                'Palm Central Private Residences is a Nakheel launch of resort-style homes across three buildings on Palm Jumeirah. Ask us for availability and the current payment plan.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/spotlight/palm-central-private-residences_banner.jpg'),
            $this->row('nakheel', 'nakheel-palm-springs', 'Palm Springs', 'Palm Springs', 'Villa', null, 'Contemporary homes', null, null,
                'Palm Springs is a new Nakheel community of contemporary homes with landscaped open space. Ask us for the unit mix and launch price.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/palm-springs/project-banner-_-desktop-1920-1080.jpg'),
            $this->row('nakheel', 'nakheel-bay-estate', 'Bay Estate', 'Dubai Islands', 'Villa', null, 'Waterfront homes and plots', null, null,
                'Bay Estate is Nakheel’s waterfront collection of homes and plots on a private island setting at Dubai Islands. Ask us which plots and homes are released.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/bay-estate/bay-estate_banner.jpg'),
            $this->row('nakheel', 'nakheel-bay-grove', 'Bay Grove Residences', 'Dubai Islands', 'Apartment', null, 'Waterfront residences', null, null,
                'Bay Grove Residences is a Nakheel waterfront residential release on Dubai Islands. Ask us for the current apartment mix and price.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/developments/projects/bay-grove-residences.jpg'),
            $this->row('nakheel', 'nakheel-como-residences', 'Como Residences', 'Palm Jumeirah', 'Apartment', null, '76 private residences', null, null,
                'Como Residences is Nakheel’s collection of 76 private residences on Palm Jumeirah. Ask us which homes are still available.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/developments/projects/como-residencesba2d50b8-c2c1-4897-9ca6-c26cdba91c08.jpg'),
            $this->row('nakheel', 'nakheel-district-one-west', 'District One West', 'District One', 'Villa', null, 'Lagoon residences', null, null,
                'District One West is Nakheel’s waterfront release on the crystal lagoon at District One in Mohammed Bin Rashid City. Ask us for villa availability.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/developments/district-one-west-banner.jpg'),
            $this->row('nakheel', 'nakheel-bay-villas', 'Bay Villas', 'Dubai Islands', 'Villa', null, 'Waterfront villas', null, null,
                'Bay Villas is a Nakheel villa release on Dubai Islands, between the beach and the landscaped parks. Ask us for the current plot and price list.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/construction-updates/bay-villas_banner1_apr-26.jpg'),
            $this->row('nakheel', 'nakheel-palm-jebel-ali', 'Palm Jebel Ali', 'Palm Jebel Ali', 'Villa', null, 'Waterfront villas and apartments', null, null,
                'Palm Jebel Ali is Nakheel’s new palm island, with waterfront villas and apartments still being released. Ask us which fronds and buildings are on sale.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/construction-updates/palm-jebel-ali_banner1_apr-26.jpg'),
            $this->row('nakheel', 'nakheel-rixos-dubai-islands', 'Rixos Dubai Islands', 'Dubai Islands', 'Apartment', null, 'Hotel and residences', null, null,
                'Rixos Dubai Islands is Nakheel’s beachfront hotel and residence on Dubai Islands, with a long beach frontage. Ask us about the branded residences still for sale.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/spotlight/new-launches/rixos-hotel-residences-dubai-islands1c0182b5-0180-4e40-870a-67e161a56cb0.jpg'),
            $this->row('nakheel', 'nakheel-naya-residences', 'Naya Residences', 'District One', 'Villa', null, 'Lagoon villas', null, null,
                'Naya Residences is Nakheel’s villa release at District One in Mohammed Bin Rashid City. Ask us for the current lagoon-facing availability.',
                'https://www.nakheel.com/images/nakheelcorporatelibraries/construction-updates/naya_banner1_apr-26.jpg'),
        ];
    }

    private function omniyat()
    {
        return [
            $this->row('omniyat', 'omniyat-the-alba-residences', 'The Alba Residences', 'Palm Jumeirah', 'Apartment', null, '88 residences and 3 super penthouses', 'Q3 2028', '2,674 to 32,758 sq.ft',
                'The Alba Residences is Omniyat’s Dorchester Collection address on Palm Jumeirah, designed by Zaha Hadid Architects. The release covers 88 residences in two to four bedrooms, plus three six-bedroom super penthouses. Ask us which homes are still available.',
                'https://cdn.prod.website-files.com/64d10d152d5483b843123d85/69c3e8fa7511fc3368cf94f0_alba-residences-01.webp'),
            $this->row('omniyat', 'omniyat-the-alba-resort-residences', 'The Alba Resort Residences', 'Palm Jumeirah', 'Apartment', null, '65 resort residences', '2028', '1,592 to 5,023 sq.ft',
                'The Alba Resort Residences is the furnished resort collection beside The Alba on Palm Jumeirah, designed by Zaha Hadid Architects and managed with Dorchester Collection. Homes are two and three bedrooms. Ask us for the current release.',
                'https://cdn.prod.website-files.com/64d10d152d5483b843123d85/6811ae4ce2cb5ef9a383282d_LIV3021_Plot31_S290_EXT_BeachHero1_R06%20Sky%20Extended.webp'),
            $this->row('omniyat', 'omniyat-orla-infinity', 'ORLA Infinity', 'Palm Jumeirah', 'Apartment', null, 'Four-bedroom duplex residences', '2027', null,
                'ORLA Infinity is Omniyat’s Dorchester Collection duplex collection on Palm Jumeirah, with four-bedroom residences due in 2027. Ask us which homes are still available.',
                'https://cdn.prod.website-files.com/64d10d152d5483b843123d85/65270e1ced371686c8529246_orla-inf-masterpiece-d.webp'),
            $this->row('omniyat', 'omniyat-orla', 'ORLA', 'Palm Jumeirah', 'Apartment', null, '89 residences, 2 super penthouses, 1 sky palace and 1 mansion', '2027', '2,799 to 30,678 sq.ft',
                'ORLA, Dorchester Collection, Dubai is Omniyat’s beachfront residence on the Palm Jumeirah crescent, designed by Foster + Partners. The collection runs from two to five bedrooms, with super penthouses, a sky palace and a mansion. Completion is set for 2027. Ask us for availability.',
                'https://cdn.prod.website-files.com/64d10d152d5483b843123d85/65270dd5c5cc5fa52831d3b9_orla-masterpieces-d.webp'),
            $this->row('omniyat', 'omniyat-vela', 'VELA', 'Marasi Bay', 'Apartment', null, '38 residences, 3 penthouses and 1 sky palace', 'Q4 2027', '4,253 to 11,727 sq.ft',
                'VELA, Dorchester Collection, Dubai is Omniyat’s waterfront tower at Marasi Bay, designed by Foster + Partners. It holds 38 residences of three to five bedrooms, three penthouses and a sky palace, with completion targeted for Q4 2027. Ask us for the current price list.',
                'https://cdn.prod.website-files.com/64d10d152d5483b843123d85/65270dbad50cb0a612dd0af2_vela-masterpiece-d.webp'),
            $this->row('omniyat', 'omniyat-vela-viento', 'VELA Viento', 'Marasi Bay', 'Apartment', null, '95 residences', 'Q3 2027', '2,792 to 20,841 sq.ft',
                'VELA Viento, Dorchester Collection, Dubai sits above Marasi Bay with 95 residences, from two-bedroom Viento homes to sky-bridge duplexes, Horizon residences and a celestial penthouse. Completion is targeted for Q3 2027. Ask us which lines are open.',
                'https://cdn.prod.website-files.com/64d10d152d5483b843123d85/655f490c85bd07c96905b1a2_vela-viento-residences-d.webp'),
            $this->row('omniyat', 'omniyat-ava', 'AVA at Palm Jumeirah', 'Palm Jumeirah', 'Apartment', null, '16 residences and 1 sky palace', '2026', '6,700 to 33,000 sq.ft',
                'AVA at Palm Jumeirah is Omniyat’s Dorchester Collection of 16 full-floor residences and one five-bedroom sky palace. Four-bedroom homes start around 6,700 sq.ft, and completion is set for 2026. Ask us which residences are still available.',
                'https://cdn.prod.website-files.com/64d10d152d5483b843123d85/65270dc478e7ea3ebd2a010f_ava-masterpieces-d.webp'),
            $this->row('omniyat', 'omniyat-one-at-palm-jumeirah', 'One at Palm Jumeirah', 'Palm Jumeirah', 'Apartment', null, 'Three and four bedroom residences and six-bedroom penthouses', '2021', null,
                'One at Palm Jumeirah is Omniyat’s completed Dorchester Collection residence on Palm Jumeirah, with three and four bedroom homes and six-bedroom penthouses. Ask us what is available to buy now.',
                'https://cdn.prod.website-files.com/64d10d152d5483b843123d85/65270de9ed371686c8524d13_opj-masterpieces-d.webp',
                ['completion_status' => 'Ready', 'is_new_project' => false]),
        ];
    }

    private function deyaar()
    {
        return [
            $this->row('deyaar', 'deyaar-dwtn-residences', 'DWTN Residences', 'Business Bay', 'Apartment', null, '1 to 4 bedroom duplexes, penthouses and a royal palace bedroom', 'Q4 2029', '764 to 18,330 sq.ft',
                'DWTN Residences is Deyaar’s Business Bay release of one to four bedroom duplexes, penthouses and a royal palace bedroom, from 764 to 18,330 sq.ft. Handover is expected in Q4 2029. Ask us for the current starting price.',
                'https://www.deyaar.ae/wp-content/uploads/2025/08/dtw_th-1.jpg'),
            $this->row('deyaar', 'deyaar-parkfive', 'ParkFive', 'Dubai Production City', 'Apartment', null, 'Studio to 3 bedroom apartments', 'Q3 2027', '433 to 1,277 sq.ft',
                'ParkFive is Deyaar’s apartment community in Dubai Production City, with studios to three bedroom homes from 433 to 1,277 sq.ft. Handover for the first buildings is expected in Q3 2027. Ask us which plots are on sale.',
                'https://www.deyaar.ae/wp-content/uploads/2024/11/DEYAAR_Arcadian03_CGI09_03_16K-Plot-4.jpg'),
            $this->row('deyaar', 'deyaar-aya', 'AYA', 'Umm Al Quwain', 'Apartment', null, 'Studio to 3 bedroom apartments', 'Q4 2027', '369 to 7,500 sq.ft',
                'AYA is Deyaar’s beachfront residence in Umm Al Quwain, with studios to three bedroom homes from 369 to 7,500 sq.ft. Handover is expected in Q4 2027. Ask us for the current price and payment plan.',
                'https://www.deyaar.ae/wp-content/uploads/2025/02/aya-thmb-1.png',
                ['state' => 'Umm Al Quwain', 'location' => 'Umm Al Quwain']),
            $this->row('deyaar', 'deyaar-eleve', 'ELEVE', 'Jebel Ali', 'Apartment', null, 'Studio to 3 bedroom apartments', 'Q2 2027', '409 to 2,938 sq.ft',
                'ELEVE is Deyaar’s Jebel Ali residence, with studios to three bedroom apartments from 409 to 2,938 sq.ft. Handover is expected in Q2 2027. Ask us for the current release and payment plan.',
                'https://www.deyaar.ae/wp-content/uploads/2024/02/DEYAAR-TOWER_Aerial-Rear-View_Night-scaled.jpg'),
            $this->row('deyaar', 'deyaar-talia', 'Talia', 'Al Furjan', 'Apartment', null, 'Studio to 2 bedroom apartments', 'Q2 2026', '670 to 1,465 sq.ft',
                'Talia is Deyaar’s Al Furjan residence, with studios to two bedroom apartments from 670 to 1,465 sq.ft. The building is in its handover phase. Ask us which homes are still for sale.',
                'https://www.deyaar.ae/wp-content/uploads/2023/07/Talia-4-scaled.jpg'),
            $this->row('deyaar', 'deyaar-mar-casa', 'Mar Casa', 'Dubai Maritime City', 'Apartment', null, 'Studio to 3 bedroom apartments', 'Q4 2026', '800 to 1,600 sq.ft',
                'Mar Casa is Deyaar’s waterfront residence at Dubai Maritime City, with studios to three bedroom apartments from 800 to 1,600 sq.ft. Handover is expected in Q4 2026. Ask us for availability.',
                'https://www.deyaar.ae/wp-content/uploads/2023/07/Rectangle-143-2-scaled.jpg'),
        ];
    }

    private function describeDevelopers($developers)
    {
        $blurbs = [
            'omniyat' => '<p>Omniyat is a Dubai developer of limited residential collections, including Dorchester Collection addresses on Palm Jumeirah and at Marasi Bay. Ask us which residences are still available.</p>',
            'deyaar' => '<p>Deyaar is a Dubai-listed developer with apartments in Business Bay, Dubai Production City, Jebel Ali, Al Furjan, Dubai Maritime City and Umm Al Quwain. Ask us for the current price and payment plan on each release.</p>',
        ];

        foreach ($blurbs as $slug => $html) {
            $developer = $developers->get($slug);
            if ($developer && blank($developer->description)) {
                $developer->description = $html;
                $developer->meta_title = $developer->meta_title ?: ($developer->name.' properties in Dubai | Elite Evolution');
                $developer->meta_description = $developer->meta_description ?: Str::limit(strip_tags($html), 160, '');
                $developer->save();
            }
        }
    }

    private function row($developer, $id, $title, $community, $propertyType, $price, $units, $handover, $size, $description, $image, array $extra = [])
    {
        return array_merge([
            'developer' => $developer,
            'id' => $id,
            'title' => $title,
            'community' => $community,
            'property_type' => $propertyType,
            'price' => $price,
            'units' => $units,
            'handover' => $handover,
            'size' => $size,
            'description' => $description,
            'image' => $image,
        ], $extra);
    }
}
