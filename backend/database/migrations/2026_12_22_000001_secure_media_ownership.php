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
ALTER TABLE media
 ADD owner_kind text NOT NULL DEFAULT 'unresolved',
 ADD organization_id uuid REFERENCES organizations(id) ON DELETE RESTRICT,
 ADD specialist_id uuid REFERENCES specialists(id) ON DELETE RESTRICT,
 ADD customer_id uuid REFERENCES customers(id) ON DELETE RESTRICT,
 ADD purpose text NOT NULL DEFAULT 'legacy',
 ADD published_at timestamptz,
 ADD consent_at timestamptz,
 ADD CONSTRAINT media_owner CHECK (
  CASE owner_kind
    WHEN 'organization' THEN organization_id IS NOT NULL AND provider_id IS NOT NULL AND num_nonnulls(organization_id,specialist_id,customer_id)=1
    WHEN 'specialist' THEN specialist_id IS NOT NULL AND num_nonnulls(organization_id,specialist_id,customer_id)=1
    WHEN 'customer' THEN customer_id IS NOT NULL AND num_nonnulls(organization_id,specialist_id,customer_id)=1
    ELSE owner_kind IN ('platform','unresolved') AND num_nonnulls(organization_id,specialist_id,customer_id)=0
  END),
 ADD CONSTRAINT media_publication CHECK (published_at IS NULL OR
   (owner_kind <> 'unresolved' AND visibility='public' AND purpose NOT IN ('verification','timeline')
    AND (owner_kind <> 'customer' OR consent_at IS NOT NULL)));
CREATE INDEX media_org_scope ON media(organization_id,provider_id,location_id);
CREATE INDEX media_specialist ON media(specialist_id);
CREATE INDEX media_customer ON media(customer_id);

-- Backfill only unique, current public profile or branding references.
-- A staff mirror of a specialist photo does not convey ownership.
WITH evidence AS (
 SELECT m.id, 'specialist' AS kind, s.id AS principal, 'portrait' AS usage
 FROM media m JOIN specialists s ON s.photo_media_id::text=m.id::text AND s.active
 UNION ALL
 SELECT m.id,'organization',p.organization_id,'branding'
 FROM media m JOIN providers p ON m.id::text IN (p.logo::text,p.cover_image::text)
 WHERE m.provider_id=p.id AND p.organization_id IS NOT NULL AND p.active
), unique_evidence AS (
 SELECT * FROM evidence WHERE id IN (SELECT id FROM evidence GROUP BY id HAVING count(*)=1)
)
UPDATE media m SET owner_kind=e.kind, purpose=e.usage,
 specialist_id=CASE WHEN e.kind='specialist' THEN e.principal END,
 organization_id=CASE WHEN e.kind='organization' THEN e.principal END,
 published_at=m.created_at
FROM unique_evidence e
WHERE m.id=e.id AND m.owner_kind='unresolved' AND m.deleted_at IS NULL
 AND m.visibility='public' AND m.disk='public' AND m.mime_type IN ('image/jpeg','image/png','image/webp','image/gif')
 AND m.attachable_id IS NULL AND m.uploader_type IN ('App\Models\User','App\Models\SpecialistAccount')
 AND NOT EXISTS (SELECT 1 FROM customer_timelines t WHERE m.id::text IN (t.before_photo::text,t.after_photo::text))
 AND NOT EXISTS (SELECT 1 FROM specialist_verifications v WHERE v.documents::text LIKE '%'||m.id::text||'%' OR position(m.path in v.documents::text)>0)
 AND (m.location_id IS NULL OR EXISTS(SELECT FROM locations l WHERE l.id=m.location_id AND l.provider_id=m.provider_id));

-- An unambiguous customer timeline is private even if originally written as public.
WITH timeline AS (
 SELECT m.id, min(t.customer_id::text)::uuid AS customer
 FROM media m JOIN customer_timelines t ON m.id::text IN (t.before_photo::text,t.after_photo::text)
 WHERE m.owner_kind='unresolved' AND m.deleted_at IS NULL AND t.customer_id IS NOT NULL
 GROUP BY m.id HAVING count(DISTINCT t.customer_id)=1
)
UPDATE media m SET owner_kind='customer', customer_id=t.customer, purpose='timeline', visibility='private'
FROM timeline t WHERE m.id=t.id;

CREATE TABLE media_grants (
 media_id uuid NOT NULL REFERENCES media(id) ON DELETE CASCADE,
 recipient_kind text NOT NULL CHECK(recipient_kind IN ('specialist','customer','provider','location')),
 recipient_id uuid NOT NULL,
 recipient_specialist uuid GENERATED ALWAYS AS (CASE WHEN recipient_kind='specialist' THEN recipient_id END) STORED REFERENCES specialists(id) ON DELETE CASCADE,
 recipient_customer uuid GENERATED ALWAYS AS (CASE WHEN recipient_kind='customer' THEN recipient_id END) STORED REFERENCES customers(id) ON DELETE CASCADE,
 recipient_provider uuid GENERATED ALWAYS AS (CASE WHEN recipient_kind='provider' THEN recipient_id END) STORED REFERENCES providers(id) ON DELETE CASCADE,
 recipient_location uuid GENERATED ALWAYS AS (CASE WHEN recipient_kind='location' THEN recipient_id END) STORED REFERENCES locations(id) ON DELETE CASCADE,
 permission text NOT NULL CHECK(permission IN ('read','assign')),
 created_at timestamptz NOT NULL DEFAULT now(),
 PRIMARY KEY(media_id,recipient_kind,recipient_id)
);
CREATE INDEX media_recipient ON media_grants(recipient_kind,recipient_id);
GRANT SELECT,INSERT,DELETE ON media_grants TO tybuel_app;

CREATE FUNCTION media_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_OP='UPDATE' AND current_user='tybuel_admin' AND OLD.disk='public' AND NEW.disk='local'
    AND OLD.published_at IS NULL AND NEW.visibility='private'
    AND (to_jsonb(OLD)-'disk'-'visibility')=(to_jsonb(NEW)-'disk'-'visibility')
 THEN RETURN NEW; END IF;
 IF TG_OP='UPDATE' AND (OLD.owner_kind,OLD.organization_id,OLD.specialist_id,OLD.customer_id,OLD.provider_id,OLD.location_id,OLD.purpose,OLD.path,OLD.disk,OLD.id)
 IS DISTINCT FROM (NEW.owner_kind,NEW.organization_id,NEW.specialist_id,NEW.customer_id,NEW.provider_id,NEW.location_id,NEW.purpose,NEW.path,NEW.disk,NEW.id)
 THEN RAISE EXCEPTION 'Immutable media identity'; END IF;
 IF TG_OP='UPDATE' AND OLD.disk='public' AND (NEW.visibility,NEW.deleted_at,NEW.published_at) IS DISTINCT FROM (OLD.visibility,OLD.deleted_at,OLD.published_at)
 THEN RAISE EXCEPTION 'Review historical public storage before restricting'; END IF;
 IF TG_OP='INSERT' AND (NEW.disk <> 'local' OR NEW.owner_kind='unresolved')
 THEN RAISE EXCEPTION 'New assets require controlled storage and ownership'; END IF;
 IF NEW.owner_kind='organization' AND NOT EXISTS(SELECT FROM providers WHERE id=NEW.provider_id AND organization_id=NEW.organization_id)
 THEN RAISE EXCEPTION 'Provider ownership mismatch'; END IF;
 IF NEW.location_id IS NOT NULL AND NOT EXISTS(SELECT FROM locations WHERE id=NEW.location_id AND provider_id=NEW.provider_id)
 THEN RAISE EXCEPTION 'Location mismatch'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER media_identity BEFORE INSERT OR UPDATE ON media FOR EACH ROW EXECUTE FUNCTION media_guard();

ALTER TABLE media ENABLE ROW LEVEL SECURITY;
ALTER TABLE media FORCE ROW LEVEL SECURITY;
ALTER TABLE media_grants ENABLE ROW LEVEL SECURITY;
ALTER TABLE media_grants FORCE ROW LEVEL SECURITY;
SQL);

        $owner = <<<'SQL'
((owner_kind='organization' AND organization_id::text=current_setting('app.current_organization_id',true)
 AND provider_id::text=current_setting('app.media_provider',true)
 AND (location_id::text=current_setting('app.media_location',true) OR current_setting('app.media_wide',true)='1'))
 OR (owner_kind='specialist' AND specialist_id::text=current_setting('app.current_specialist_id',true))
 OR (owner_kind='customer' AND customer_id::text=current_setting('app.current_customer_id',true))
 OR (owner_kind='platform' AND current_setting('app.media_platform',true)='1'))
SQL;
        $recipient = <<<'SQL'
recipient_id::text=CASE recipient_kind
 WHEN 'specialist' THEN current_setting('app.current_specialist_id',true)
 WHEN 'customer' THEN current_setting('app.current_customer_id',true)
 WHEN 'provider' THEN CASE WHEN current_setting('app.media_wide',true)='1' THEN current_setting('app.media_provider',true) END
 WHEN 'location' THEN current_setting('app.media_location',true) END
SQL;
        // The grant policy uses a separate owner predicate to avoid circular RLS.
        $db->unprepared(<<<SQL
CREATE POLICY media_owner_access ON media FOR ALL TO tybuel_app USING ($owner) WITH CHECK ($owner);
CREATE POLICY media_admin_read ON media FOR SELECT TO tybuel_admin USING (true);
CREATE POLICY media_quarantine ON media FOR UPDATE TO tybuel_admin USING (disk='public' AND published_at IS NULL)
 WITH CHECK (disk='local' AND visibility='private' AND published_at IS NULL);
CREATE FUNCTION media_controls(asset uuid) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
 SET search_path = pg_catalog, public AS \$\$ SELECT EXISTS(SELECT FROM media WHERE id=asset AND deleted_at IS NULL AND $owner) \$\$;
REVOKE ALL ON FUNCTION media_controls(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION media_controls(uuid) TO tybuel_app;
CREATE POLICY media_grant_manager ON media_grants FOR ALL TO tybuel_app USING (media_controls(media_id)) WITH CHECK (media_controls(media_id));
CREATE POLICY media_grant_reader ON media_grants FOR SELECT TO tybuel_app USING ($recipient);
CREATE POLICY media_shared ON media FOR SELECT TO tybuel_app USING
 (deleted_at IS NULL AND owner_kind <> 'unresolved' AND EXISTS(SELECT FROM media_grants WHERE media_id=media.id AND ($recipient)));
CREATE VIEW published_images WITH (security_barrier=true) AS
 SELECT id,provider_id,location_id,purpose,alt_text,metadata->>'caption' AS caption,created_at,
 mime_type, CASE WHEN disk='public' THEN path END AS legacy_path
 FROM media WHERE published_at IS NOT NULL AND visibility='public' AND deleted_at IS NULL
 AND owner_kind <> 'unresolved' AND mime_type IN ('image/jpeg','image/png','image/webp','image/gif');
GRANT SELECT ON published_images TO tybuel_app;
SQL);
    }

    public function down(): void
    {
        throw new LogicException('Ownership and consent must be retained. Use a reviewed forward migration.');
    }
};
