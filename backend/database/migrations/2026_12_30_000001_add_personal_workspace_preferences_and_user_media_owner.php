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
ALTER TABLE users
 ADD COLUMN personal_preferences jsonb,
 ADD COLUMN phone varchar(40);

ALTER TABLE media ADD COLUMN owner_user_id bigint REFERENCES users(id) ON DELETE RESTRICT;
ALTER TABLE media DROP CONSTRAINT media_owner;

-- Historical profile references are the only evidence used to reassign an
-- older unresolved upload. Temporarily remove the immutable-identity trigger
-- inside this migration transaction, then restore it immediately.
DROP TRIGGER media_identity ON media;

-- Backfill only uniquely referenced profile assets whose uploader agrees with
-- the owning account. Ambiguous historical files remain quarantined.
WITH owners AS (
 SELECT m.id, min(u.id) AS user_id
 FROM users u JOIN media m ON m.id=u.profile_media_id AND m.uploaded_by=u.id
 WHERE m.owner_kind='unresolved' AND m.deleted_at IS NULL
 GROUP BY m.id HAVING count(DISTINCT u.id)=1
)
UPDATE media m SET owner_kind='user', owner_user_id=o.user_id, purpose='profile',
 published_at=CASE WHEN m.visibility='public' THEN coalesce(m.published_at,m.created_at) ELSE m.published_at END
FROM owners o WHERE m.id=o.id;

CREATE TRIGGER media_identity BEFORE INSERT OR UPDATE ON media FOR EACH ROW EXECUTE FUNCTION media_guard();
ALTER TABLE media ADD CONSTRAINT media_owner CHECK (
 CASE owner_kind
  WHEN 'organization' THEN organization_id IS NOT NULL AND provider_id IS NOT NULL
   AND num_nonnulls(organization_id,specialist_id,customer_id,owner_user_id)=1
  WHEN 'specialist' THEN specialist_id IS NOT NULL
   AND num_nonnulls(organization_id,specialist_id,customer_id,owner_user_id)=1
  WHEN 'customer' THEN customer_id IS NOT NULL
   AND num_nonnulls(organization_id,specialist_id,customer_id,owner_user_id)=1
  WHEN 'user' THEN owner_user_id IS NOT NULL
   AND num_nonnulls(organization_id,specialist_id,customer_id,owner_user_id)=1
  ELSE owner_kind IN ('platform','unresolved')
   AND num_nonnulls(organization_id,specialist_id,customer_id,owner_user_id)=0
 END);
CREATE INDEX media_user_owner ON media(owner_user_id) WHERE owner_user_id IS NOT NULL;

CREATE FUNCTION media_user_identity_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_OP='UPDATE' AND (OLD.owner_kind,OLD.owner_user_id) IS DISTINCT FROM (NEW.owner_kind,NEW.owner_user_id)
 THEN RAISE EXCEPTION 'Immutable media identity'; END IF;
 IF (NEW.owner_kind='user') IS DISTINCT FROM (NEW.owner_user_id IS NOT NULL)
 THEN RAISE EXCEPTION 'User media requires one user owner'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER media_user_identity BEFORE INSERT OR UPDATE ON media
 FOR EACH ROW EXECUTE FUNCTION media_user_identity_guard();

DROP POLICY media_owner_access ON media;
CREATE POLICY media_owner_access ON media FOR ALL TO tybuel_app USING (
 (owner_kind='organization' AND organization_id::text=current_setting('app.current_organization_id',true)
  AND provider_id::text=current_setting('app.media_provider',true)
  AND (location_id::text=current_setting('app.media_location',true) OR current_setting('app.media_wide',true)='1'))
 OR (owner_kind='specialist' AND specialist_id::text=current_setting('app.current_specialist_id',true))
 OR (owner_kind='customer' AND customer_id::text=current_setting('app.current_customer_id',true))
 OR (owner_kind='user' AND owner_user_id::text=current_setting('app.media_user',true))
 OR (owner_kind='platform' AND current_setting('app.media_platform',true)='1')
) WITH CHECK (
 (owner_kind='organization' AND organization_id::text=current_setting('app.current_organization_id',true)
  AND provider_id::text=current_setting('app.media_provider',true)
  AND (location_id::text=current_setting('app.media_location',true) OR current_setting('app.media_wide',true)='1'))
 OR (owner_kind='specialist' AND specialist_id::text=current_setting('app.current_specialist_id',true))
 OR (owner_kind='customer' AND customer_id::text=current_setting('app.current_customer_id',true))
 OR (owner_kind='user' AND owner_user_id::text=current_setting('app.media_user',true))
 OR (owner_kind='platform' AND current_setting('app.media_platform',true)='1')
);
CREATE OR REPLACE FUNCTION media_controls(asset uuid) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
 SET search_path = pg_catalog, public AS $$
 SELECT EXISTS(SELECT FROM media WHERE id=asset AND deleted_at IS NULL AND (
  (owner_kind='organization' AND organization_id::text=current_setting('app.current_organization_id',true)
   AND provider_id::text=current_setting('app.media_provider',true)
   AND (location_id::text=current_setting('app.media_location',true) OR current_setting('app.media_wide',true)='1'))
  OR (owner_kind='specialist' AND specialist_id::text=current_setting('app.current_specialist_id',true))
  OR (owner_kind='customer' AND customer_id::text=current_setting('app.current_customer_id',true))
  OR (owner_kind='user' AND owner_user_id::text=current_setting('app.media_user',true))
  OR (owner_kind='platform' AND current_setting('app.media_platform',true)='1')))
 $$;
REVOKE ALL ON FUNCTION media_controls(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION media_controls(uuid) TO tybuel_app;
SQL);
    }

    public function down(): void
    {
        throw new LogicException('Personal media ownership and preferences must be retained. Use a reviewed forward migration.');
    }
};
