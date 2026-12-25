<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql_tybuel_admin';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $db->unprepared(<<<'SQL'
ALTER TABLE users ADD profile_media_id uuid REFERENCES media(id);
CREATE TABLE media_gallery_items (
 id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
 provider_id uuid NOT NULL REFERENCES providers ON DELETE CASCADE,
 location_id uuid REFERENCES locations ON DELETE CASCADE,
 media_id uuid NOT NULL REFERENCES media,
 created_at timestamptz NOT NULL DEFAULT now(),
 UNIQUE NULLS NOT DISTINCT(provider_id,location_id,media_id)
);
INSERT INTO media_gallery_items(provider_id,location_id,media_id,created_at)
 SELECT provider_id,location_id,id,created_at FROM media
 WHERE purpose='gallery' AND owner_kind='organization' AND deleted_at IS NULL;
ALTER TABLE media_gallery_items ENABLE ROW LEVEL SECURITY;
ALTER TABLE media_gallery_items FORCE ROW LEVEL SECURITY;
CREATE POLICY gallery_workspace ON media_gallery_items TO tybuel_app USING (
 provider_id::text=current_setting('app.media_provider',true)
 AND (current_setting('app.media_wide',true)='1' OR location_id::text=current_setting('app.media_location',true))
);
REVOKE ALL ON media_gallery_items FROM PUBLIC,tybuel_app;
GRANT SELECT,INSERT,DELETE ON media_gallery_items TO tybuel_app;
CREATE VIEW published_gallery WITH (security_barrier=true) AS
 SELECT DISTINCT ON(g.provider_id,g.location_id,m.id) m.id,g.provider_id,g.location_id,m.alt_text,m.caption,m.legacy_path,g.created_at
 FROM media_gallery_items g JOIN published_images m ON g.media_id=m.id;
GRANT SELECT ON published_gallery TO tybuel_app;

CREATE TABLE media_usages (
 media_id uuid REFERENCES media ON DELETE RESTRICT,
 consumer text NOT NULL, consumer_id text NOT NULL, slot text NOT NULL,
 provider_id uuid, location_id uuid, specialist_id uuid, customer_id uuid,
 grant_kind text, grant_id uuid,
 authority text NOT NULL, assigned_at timestamptz,
 PRIMARY KEY (media_id,consumer,consumer_id,slot),
 FOREIGN KEY(media_id,grant_kind,grant_id) REFERENCES media_grants(media_id,recipient_kind,recipient_id)
);
CREATE INDEX media_usage_consumer ON media_usages(consumer,consumer_id,slot);
CREATE INDEX media_usage_scope ON media_usages(provider_id,location_id);
ALTER TABLE media_usages ENABLE ROW LEVEL SECURITY;
ALTER TABLE media_usages FORCE ROW LEVEL SECURITY;
REVOKE ALL ON media_usages FROM PUBLIC,tybuel_app;
GRANT SELECT ON media_usages TO tybuel_app;
CREATE POLICY usage_visible ON media_usages FOR SELECT TO tybuel_app USING (
 CASE WHEN customer_id IS NOT NULL THEN customer_id::text=current_setting('app.current_customer_id',true)
 WHEN specialist_id IS NOT NULL THEN specialist_id::text=current_setting('app.current_specialist_id',true)
 WHEN consumer='users' THEN consumer_id=current_setting('app.media_user',true)
 ELSE provider_id::text=current_setting('app.media_provider',true)
 AND (current_setting('app.media_wide',true)='1' OR location_id::text=current_setting('app.media_location',true)) END
);

-- Boolean only. Never return other consumers' identities through the conflict guard.
CREATE FUNCTION media_in_use(asset uuid) RETURNS boolean LANGUAGE sql VOLATILE SECURITY DEFINER
 SET search_path=pg_catalog,public AS $$
 SELECT media_controls(asset) AND EXISTS(SELECT FROM media_usages WHERE media_id=asset)
$$;
REVOKE ALL ON FUNCTION media_in_use(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION media_in_use(uuid) TO tybuel_app;
CREATE FUNCTION protect_used_media() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER
 SET search_path=pg_catalog,public AS $$
BEGIN
 IF NEW.deleted_at IS NOT NULL AND EXISTS(SELECT FROM media_usages WHERE media_id=OLD.id) THEN
  RAISE EXCEPTION 'Media in use' USING ERRCODE='23503';
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER protect_used_media BEFORE UPDATE OF deleted_at ON media FOR EACH ROW EXECUTE FUNCTION protect_used_media();

-- Domain columns remain the write contract. This projection is maintained only by triggers.
CREATE FUNCTION record_media_slot(t text,j jsonb,k text,historical boolean) RETURNS void
 LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public AS $$
DECLARE
 ref text; m media%ROWTYPE; pid uuid; lid uuid; sid uuid; cid uuid; g media_grants%ROWTYPE;
 actor text; owned boolean; seen uuid[]:='{}';
BEGIN
 pid:=CASE WHEN t='providers' THEN j->>'id' ELSE j->>'provider_id' END;
 lid:=j->>'location_id';
 IF t='specialists' THEN sid:=j->>'id'; END IF;
 IF t='customer_timelines' THEN cid:=j->>'customer_id'; END IF;
 IF j->>'deleted_at' IS NULL THEN
 FOR ref IN SELECT jsonb_array_elements_text(CASE WHEN jsonb_typeof(j->k)='array' THEN j->k ELSE jsonb_build_array(j->k) END)
 LOOP
  CONTINUE WHEN ref IS NULL OR ref='';
  SELECT * INTO m FROM media WHERE id=CASE WHEN ref ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$' THEN ref::uuid END OR (disk='public' AND (ref=path OR right(ref,length(path)+9)='/storage/'||path)) FOR UPDATE;
  IF NOT FOUND THEN
   IF historical OR (ref !~* '^[0-9a-f-]{36}$' AND k NOT IN ('media_id','image_media_id','photo_media_id','profile_media_id')) THEN CONTINUE; END IF;
   RAISE EXCEPTION 'Unknown media' USING ERRCODE='23503';
  END IF;
  IF m.id=ANY(seen) THEN RAISE EXCEPTION 'Duplicate media usage' USING ERRCODE='23505'; END IF;
  seen:=array_append(seen,m.id);
  CONTINUE WHEN EXISTS(SELECT FROM media_usages WHERE media_id=m.id AND consumer=t AND consumer_id=j->>'id'
    AND slot=k AND provider_id IS NOT DISTINCT FROM pid AND location_id IS NOT DISTINCT FROM lid
    AND specialist_id IS NOT DISTINCT FROM sid AND customer_id IS NOT DISTINCT FROM cid);
  IF m.deleted_at IS NOT NULL OR m.owner_kind='unresolved' OR m.purpose='verification'
    OR (lid IS NOT NULL AND NOT EXISTS(SELECT FROM locations WHERE id=lid AND provider_id=pid))
  THEN RAISE EXCEPTION 'Invalid media target' USING ERRCODE='42501'; END IF;
  IF NOT historical AND t='testimonials' AND (j->>'consent_given')::boolean IS NOT TRUE THEN
   RAISE EXCEPTION 'Testimonial consent required' USING ERRCODE='42501';
  END IF;
  g:=NULL;
  owned:=CASE
    WHEN t='customer_timelines' THEN m.customer_id=cid AND m.purpose='timeline' AND m.visibility='private'
    WHEN t='users' THEN m.uploaded_by::text=j->>'id' AND m.purpose='profile'
    WHEN t='specialists' THEN m.specialist_id=sid
    WHEN t='services' AND m.specialist_id IS NOT NULL AND EXISTS(
      SELECT FROM specialist_assignments WHERE specialist_id=m.specialist_id AND provider_id=pid
       AND status='ACTIVE' AND (ends_at IS NULL OR ends_at>=current_date)
       AND m.specialist_id::text=current_setting('app.current_specialist_id',true))
      THEN true
    WHEN t='staff' AND k='photo' AND m.specialist_id IS NOT NULL AND EXISTS(
      SELECT FROM specialists s JOIN specialist_assignments sa ON sa.specialist_id=s.id
      WHERE s.id=m.specialist_id AND s.photo_media_id=m.id AND sa.staff_id=(j->>'id')::uuid
       AND sa.provider_id=pid AND sa.status='ACTIVE')
      AND (historical OR current_setting('app.onboarding_portrait',true)=m.id::text) THEN true
    ELSE m.owner_kind='organization' AND m.provider_id=pid AND (m.location_id IS NULL OR m.location_id=lid)
      AND EXISTS(SELECT FROM providers WHERE id=pid AND organization_id=m.organization_id)
  END;
  IF NOT coalesce(owned,false) THEN
   SELECT * INTO g FROM media_grants WHERE media_id=m.id AND permission='assign' AND
     ((recipient_kind='specialist' AND recipient_id=sid) OR
      (t NOT IN ('specialists','customer_timelines','users') AND
       ((recipient_kind='provider' AND recipient_id=pid) OR (recipient_kind='location' AND recipient_id=lid))))
     ORDER BY recipient_kind LIMIT 1 FOR UPDATE;
   IF NOT FOUND OR m.published_at IS NULL OR ref<>m.id::text THEN RAISE EXCEPTION 'Media assignment denied' USING ERRCODE='42501'; END IF;
  END IF;
  IF (m.owner_kind='customer' OR m.purpose='timeline') AND t<>'customer_timelines' THEN
   RAISE EXCEPTION 'Personal media cannot be reused here' USING ERRCODE='42501';
  END IF;
  actor:=CASE WHEN historical THEN 'historical' ELSE coalesce(nullif(current_setting('app.media_actor',true),''),session_user) END;
  INSERT INTO media_usages VALUES(m.id,t,j->>'id',k,pid,lid,sid,cid,g.recipient_kind,g.recipient_id,actor,
    CASE WHEN NOT historical THEN clock_timestamp() END)
  ON CONFLICT(media_id,consumer,consumer_id,slot) DO UPDATE SET
    provider_id=excluded.provider_id,location_id=excluded.location_id,customer_id=excluded.customer_id,
    specialist_id=excluded.specialist_id,grant_kind=excluded.grant_kind,grant_id=excluded.grant_id,
    authority=excluded.authority,assigned_at=excluded.assigned_at;
 END LOOP;
 END IF;
 DELETE FROM media_usages WHERE consumer=t AND consumer_id=j->>'id' AND slot=k AND NOT(media_id=ANY(seen));
END $$;
REVOKE ALL ON FUNCTION record_media_slot(text,jsonb,text,boolean) FROM PUBLIC;

CREATE FUNCTION sync_media_slot() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER
 SET search_path=pg_catalog,public AS $$
DECLARE k text; j jsonb;
BEGIN
 IF TG_OP='DELETE' THEN
  DELETE FROM media_usages WHERE consumer=TG_TABLE_NAME AND consumer_id=OLD.id::text;
 ELSE
  j:=to_jsonb(NEW);
  FOREACH k IN ARRAY TG_ARGV LOOP
   IF TG_OP='INSERT' OR (to_jsonb(OLD)->k,to_jsonb(OLD)->'deleted_at',to_jsonb(OLD)->'provider_id',to_jsonb(OLD)->'location_id',to_jsonb(OLD)->'customer_id')
    IS DISTINCT FROM (j->k,j->'deleted_at',j->'provider_id',j->'location_id',j->'customer_id') THEN
    PERFORM record_media_slot(TG_TABLE_NAME,j,k,false);
   END IF;
  END LOOP;
 END IF;
 RETURN NULL;
END $$;

-- Revoke only the placements which depend on this exact grant.
CREATE FUNCTION detach_media_grant() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER
 SET search_path=pg_catalog,public AS $$
DECLARE u media_usages%ROWTYPE;
BEGIN
 IF OLD.permission='assign' AND (TG_OP='DELETE' OR NEW.permission<>'assign') THEN
  FOR u IN SELECT * FROM media_usages WHERE media_id=OLD.media_id AND grant_kind=OLD.recipient_kind AND grant_id=OLD.recipient_id LOOP
   IF u.consumer='media_gallery_items' THEN DELETE FROM media_gallery_items WHERE id=u.consumer_id::uuid;
   ELSIF u.slot IN ('portfolio','images') THEN
    EXECUTE format('UPDATE public.%I SET %I=(%I::jsonb - $1)::json WHERE id=$2',u.consumer,u.slot,u.slot) USING u.media_id::text,u.consumer_id::uuid;
   ELSE
    EXECUTE format('UPDATE public.%I SET %I=NULL WHERE id=$1 AND %I::text=$2',u.consumer,u.slot,u.slot) USING u.consumer_id::uuid,u.media_id::text;
   END IF;
  END LOOP;
 END IF;
 RETURN CASE WHEN TG_OP='DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER release_grant BEFORE DELETE OR UPDATE ON media_grants FOR EACH ROW EXECUTE FUNCTION detach_media_grant();
SQL);
        $slots = [
            'providers'=>['logo','cover_image'],
            'brand_experiences'=>['background_image'],
            'services'=>['image_media_id','image_path','images'],
            'specialists'=>['photo_media_id','portfolio','photo','profile_image'],
            'staff'=>['photo','portfolio'],
            'customer_timelines'=>['before_photo','after_photo'],
            'testimonials'=>['media_id'],
            'media_gallery_items'=>['media_id'],
            'users'=>['profile_media_id'],
        ];
        foreach ($slots as $table=>$fields) {
            $args = "'".implode("','",$fields)."'";
            $db->statement("CREATE TRIGGER sync_media AFTER INSERT OR UPDATE OR DELETE ON $table FOR EACH ROW EXECUTE FUNCTION sync_media_slot($args)");
            foreach ($fields as $field) {
                $db->select("SELECT record_media_slot('$table',to_jsonb(x),'$field',true) FROM $table x WHERE $field IS NOT NULL");
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('Preserve placement history. Use a reviewed forward migration.');
    }
};
