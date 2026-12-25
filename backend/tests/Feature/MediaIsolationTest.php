<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Transactional scratch schema only. Never migrate or change the owners of the shared test tables. */
class MediaIsolationTest extends TestCase
{
    public function test_runtime_media_policies(): void
    {
        $db = DB::connection('pgsql');
        $this->assertSame('yo_salon_test',$db->selectOne('select current_database() as db')->db);
        $schema = 'ms02_'.bin2hex(random_bytes(6));
        $migration = require database_path('migrations/2026_12_22_000001_secure_media_ownership.php');
        $queries = DB::connection('pgsql_tybuel_admin')->pretend(fn()=>$migration->up());
        $db->beginTransaction();
        try {
            $db->unprepared("CREATE SCHEMA $schema AUTHORIZATION tybuel_admin;
                SET LOCAL search_path = $schema;
                SET LOCAL ROLE tybuel_admin;
                GRANT USAGE ON SCHEMA $schema TO tybuel_app;
                CREATE TABLE organizations(id uuid PRIMARY KEY);
                CREATE TABLE specialists(id uuid PRIMARY KEY,photo_media_id uuid,active boolean DEFAULT true);
                CREATE TABLE customers(id uuid PRIMARY KEY);
                CREATE TABLE providers(id uuid PRIMARY KEY, organization_id uuid, logo text,cover_image text,active boolean DEFAULT true);
                CREATE TABLE locations(id uuid PRIMARY KEY,provider_id uuid);
                CREATE TABLE specialist_verifications(documents json);
                CREATE TABLE customer_timelines(before_photo text,after_photo text,customer_id uuid);
                CREATE TABLE media(id uuid PRIMARY KEY, provider_id uuid, location_id uuid, visibility text DEFAULT 'private',
                    disk text DEFAULT 'local', path text, mime_type text DEFAULT 'image/jpeg', alt_text text, metadata json,
                    created_at timestamp DEFAULT now(), updated_at timestamp, deleted_at timestamp, attachable_id text, uploader_type text,
                    uploader_id text, uploaded_by bigint, attachable_type text, filename text, width int, height int, size bigint);
                GRANT SELECT ON ALL TABLES IN SCHEMA $schema TO tybuel_app;
                GRANT INSERT,UPDATE,DELETE ON media TO tybuel_app;");
            $ids = array_map(fn()=> (string) Str::uuid(),range(1,16));
            [$o,$other,$p,$l,$s,$cust,$second,$business,$portrait,$personal,$platform,$unknown,$logo,$wrong,$otherP,$otherL]=$ids;
            $db->unprepared("INSERT INTO organizations VALUES ('$o'),('$other');
                INSERT INTO providers(id,organization_id,logo,cover_image) VALUES ('$p','$o','$logo',NULL),('$otherP','$other',NULL,NULL);
                INSERT INTO locations VALUES ('$l','$p'),('$otherL','$otherP');
                INSERT INTO specialists(id,photo_media_id) VALUES ('$s',NULL);
                INSERT INTO customers VALUES ('$cust'),('$second');
                INSERT INTO media(id,provider_id,visibility,disk,uploader_type) VALUES
                ('$logo','$p','public','public','App\Models\User'),('$unknown','$p','public','public','App\Models\User');");
            foreach ($queries as $query) {
                $db->unprepared(str_replace('pg_catalog, public',"pg_catalog, $schema",$query['query']));
            }
            $this->assertSame('unresolved',$db->table('media')->where('id',$unknown)->value('owner_kind'));
            $db->unprepared('SET LOCAL ROLE tybuel_app');
            $this->assertSame('tybuel_app',$db->selectOne('select current_user as actor')->actor);
            $this->assertFalse($db->selectOne('select rolsuper or rolbypassrls as elevated from pg_roles where rolname=current_user')->elevated);
            $count = fn()=> $db->table('media')->count();
            $this->assertSame(0,$count());
            $this->assertSame([$logo],$db->table('published_images')->pluck('id')->all());
            $as = function ($vars) use ($db) {
                foreach (['current_organization_id','media_provider','media_location','media_wide','current_specialist_id','current_customer_id','media_platform'] as $key) {
                    $db->selectOne('select set_config(?,?,true)',['app.'.$key,$vars[$key]??'']);
                }
            };
            $denied = function ($sql) use ($db) {
                $db->unprepared('SAVEPOINT denied');
                try {
                    $db->unprepared($sql);
                    $this->fail('Mutation unexpectedly allowed');
                } catch (\Illuminate\Database\QueryException $e) {
                    $this->assertContains($e->getCode(),['42501','P0001','23514']);
                } finally {
                    $db->unprepared('ROLLBACK TO SAVEPOINT denied');
                }
            };
            $org = ['current_organization_id'=>$o,'media_provider'=>$p,'media_location'=>$l];
            $as($org);
            $db->unprepared("INSERT INTO media(id,owner_kind,organization_id,provider_id,location_id,purpose) VALUES ('$business','organization','$o','$p','$l','gallery')");
            $this->assertSame(1,$count());
            $denied("UPDATE media SET organization_id='$other'");
            $as($org+['media_wide'=>'1']);
            $this->assertSame(2,$count());
            $denied("INSERT INTO media(id,owner_kind,organization_id,provider_id,location_id) VALUES ('$wrong','organization','$o','$p','$otherL')");
            $db->unprepared("UPDATE media SET published_at=now(), visibility='public' WHERE id='$business'");
            $this->assertSame(1,$db->table('published_images')->where('purpose','gallery')->where('provider_id',$p)->count());
            $this->assertSame(0,$db->table('published_images')->where('purpose','gallery')->where('provider_id',$otherP)->count());
            $this->assertSame(0,$db->table('published_images')->where('purpose','gallery')->where('location_id',$otherL)->count());
            $db->table('media')->where('id',$business)->update(['deleted_at'=>now()]);
            $this->assertSame(0,$db->table('published_images')->where('purpose','gallery')->count());
            $as(['current_organization_id'=>$other,'media_provider'=>$otherP,'media_wide'=>'1']);
            $this->assertSame(0,$count());
            $this->assertSame(0,$db->table('media')->delete());
            $denied("INSERT INTO media(id,owner_kind,organization_id,provider_id) VALUES ('$wrong','organization','$o','$p')");
            $as(['current_specialist_id'=>$s]);
            $db->unprepared("INSERT INTO media(id,owner_kind,specialist_id) VALUES ('$portrait','specialist','$s')");
            $this->assertSame(1,$count());
            $as($org);
            $this->assertFalse($db->table('media')->where('id',$portrait)->exists());
            $as(['current_specialist_id'=>$s]);
            $db->table('media_grants')->insert(['media_id'=>$portrait,'recipient_kind'=>'provider','recipient_id'=>$p,'permission'=>'read']);
            $as($org+['media_wide'=>'1']);
            $this->assertTrue($db->table('media')->where('id',$portrait)->exists());
            $this->assertSame(0,$db->table('media')->where('id',$portrait)->delete());
            $as(['current_specialist_id'=>$s]);
            $db->table('media_grants')->delete();
            $as($org+['media_wide'=>'1']);
            $this->assertFalse($db->table('media')->where('id',$portrait)->exists());
            $as(['current_customer_id'=>$cust]);
            $db->unprepared("INSERT INTO media(id,owner_kind,customer_id) VALUES ('$personal','customer','$cust')");
            $denied("UPDATE media SET visibility='public',published_at=now()");
            $db->unprepared("INSERT INTO media_grants(media_id,recipient_kind,recipient_id,permission) VALUES ('$personal','specialist','$s','read')");
            $as(['current_customer_id'=>$second]);
            $this->assertSame(0,$count());
            $as(['current_specialist_id'=>$s]);
            $this->assertSame(2,$count());
            $this->assertSame(0,$db->table('media')->where('id',$personal)->delete());
            $as(['current_customer_id'=>$cust]);
            $db->table('media_grants')->delete();
            $as(['current_specialist_id'=>$s]);
            $this->assertSame(1,$count());
            $denied("INSERT INTO media(id,owner_kind) VALUES ('$platform','platform')");
            $as(['media_platform'=>'1']);
            $db->unprepared("INSERT INTO media(id,owner_kind,purpose,visibility,published_at) VALUES ('$platform','platform','image','public',now())");
            $this->assertSame(1,$count());
            $as([]);
            $this->assertSame(0,$count());
            $this->assertTrue($db->table('published_images')->where('id',$platform)->exists());

            \Illuminate\Support\Facades\Storage::fake('local');
            $account = new \App\Models\PortalAccount(['customer_id'=>$cust]);
            $account->id = (string) Str::uuid();
            $this->actingAs($account,'portal');
            $service = app(\App\Services\MediaService::class);
            $item = $service->upload(\Illuminate\Http\UploadedFile::fake()->image('personal.png',12,12));
            $this->assertSame('customer',$item->owner_kind);
            $this->assertSame('private',$item->visibility);
            $this->assertSame('local',$item->disk);
            $this->assertNull($item->url);
            $this->assertSame(0,$count());
            $controller = app(\App\Http\Controllers\Api\V1\MediaController::class);
            $request = \Illuminate\Http\Request::create('/','GET');
            $request->setUserResolver(fn()=>$account);
            $this->assertSame(200,$controller->file($request,$item->id)->getStatusCode());
            $account->customer_id = $second;
            try {
                $controller->file($request,$item->id);
                $this->fail('Other customer received file');
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                $this->assertTrue(true);
            }
            $this->assertSame(0,$count());
        } finally {
            $db->rollBack();
        }
    }
}
