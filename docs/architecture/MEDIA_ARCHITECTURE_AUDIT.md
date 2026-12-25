# Media Architecture Audit Report

## Audit Date: August 11, 2026

### 1. Storage Location ✅
**Current Status:** Files are stored using Laravel's `public` disk
- **Path:** `storage/app/public/`
- **URL:** Served via `public/storage` symlink
- **Disk Configuration:** `config/filesystems.php`

**Assessment:** Appropriate for local development.

---

### 2. Production Storage Readiness ⚠️
**Current Status:** Using local filesystem storage
- **Driver:** `local`
- **Location:** Application server disk
- **S3 Configuration:** Available but not configured (AWS credentials empty in .env)

**Assessment:** NOT production-ready for object storage.

**Recommendation:** Configure S3 or S3-compatible storage (Supabase, DigitalOcean Spaces, etc.) for production.

**Migration Steps:**
1. Set environment variables:
   ```env
   FILESYSTEM_DISK=s3
   AWS_ACCESS_KEY_ID=your_key
   AWS_SECRET_ACCESS_KEY=your_secret
   AWS_DEFAULT_REGION=us-east-1
   AWS_BUCKET=yo-salon-media
   AWS_URL=https://your-bucket.s3.amazonaws.com
   AWS_ENDPOINT=https://s3.amazonaws.com
   ```

2. Update `MediaService` to use `s3` disk by default in production
3. Run `php artisan storage:link` is not needed for S3
4. Test uploads and URL generation

---

### 3. Reference-Safe Deletion ✅
**Current Status:** Implemented reference checking
- **Method:** `MediaService::isReferenced()`
- **Checked Entities:**
  - Services (`image_media_id`)
  - Staff (`photo`)
  - Provider (`logo`, `cover_image`)
  - BrandExperience (`logo`, `background_image`)
  - CustomerTimeline (`before_photo`, `after_photo`)

**Behavior:**
- If media is referenced: Delete only DB record, keep file
- If media is not referenced: Delete both file and DB record

**Assessment:** Reference-safe deletion implemented correctly.

---

### 4. Failed Upload Handling ✅
**Current Status:** Transactional uploads with cleanup
- **Upload Method:** Wrapped in `DB::transaction`
- **Base64 Upload:** Uses try-finally for temp file cleanup
- **Behavior:** If DB insert fails, file storage is rolled back. If file storage fails, DB record is not created.

**Assessment:** Orphaned files and DB records are prevented.

---

### 5. Transactional Image Replacement ✅
**Current Status:** All media operations use transactions
- **Upload:** `DB::transaction` wraps file storage + DB record
- **Delete:** `DB::transaction` wraps reference check + deletion
- **Replacement:** Controllers delete old media before uploading new one

**Assessment:** Image replacement is atomic and safe.

---

### 6. Media Authorization ✅
**Current Status:** Authorization checks in MediaController
- **Show Method:** Verifies user's salon/provider matches media's salon/provider
- **Destroy Method:** Same authorization check
- **Upload Methods:** Automatically associates with user's current salon/provider

**Assessment:** Cross-salon media access is prevented.

---

### 7. Public URL Safety ✅
**Current Status:** Uses Laravel Storage facade for URL generation
- **Method:** `Storage::disk($media->disk)->url($media->path)`
- **Behavior:** Respects disk configuration (local vs S3)
- **Visibility:** Public disk serves files publicly

**Assessment:** URLs are generated correctly based on storage driver.

---

### 8. Image Validation ✅
**Current Status:** Comprehensive validation in MediaController
- **File Upload:**
  - Mime types: `jpeg,png,jpg,gif,webp,svg`
  - Max size: 10MB
  - Directory: max 255 chars
  - Alt text: max 500 chars
- **Base64 Upload:**
  - Max string size: 10MB
  - Same directory/alt text limits

**Assessment:** Image type, size, and metadata are validated.

---

### 9. Legacy Field Migration Path ⚠️
**Current Status:** Mixed legacy and new fields

**Legacy Fields (to be deprecated):**
- `services.image_path` (string path)
- `staff.photo` (can be path or UUID)
- `providers.logo` (can be path or UUID)
- `providers.cover_image` (can be path or UUID)
- `brand_experiences.logo` (can be path or UUID)
- `brand_experiences.background_image` (can be path or UUID)
- `customer_timeline.before_photo` (can be path or UUID)
- `customer_timeline.after_photo` (can be path or UUID)

**New Fields (standardized):**
- `services.image_media_id` (UUID)
- `staff.photo` (UUID - cast to uuid)
- `providers.logo` (UUID - cast to uuid)
- `providers.cover_image` (UUID - cast to uuid)

**Migration Strategy:**
1. **Phase 1:** Backward compatibility (current state)
   - Accessors check for UUID first, fall back to path
   - Controllers handle both formats

2. **Phase 2:** Data migration script
   - Create migration script to convert legacy paths to media records
   - Update all legacy paths to new media UUIDs
   - Remove old path files after successful migration

3. **Phase 3:** Remove legacy fields
   - Drop `image_path` from services
   - Remove path fallback logic from accessors
   - Update controllers to only accept media UUIDs

**Assessment:** Migration path exists but requires execution.

---

## Summary

| Audit Item | Status | Notes |
|------------|--------|-------|
| Storage Location | ✅ | Local storage configured |
| Production Storage | ⚠️ | Needs S3/object storage config |
| Reference-Safe Deletion | ✅ | Implemented |
| Failed Upload Handling | ✅ | Transactional with cleanup |
| Transactional Replacement | ✅ | All operations use transactions |
| Media Authorization | ✅ | Salon/provider isolation |
| Public URL Safety | ✅ | Storage facade used |
| Image Validation | ✅ | Type, size, metadata validated |
| Legacy Migration | ⚠️ | Path defined, not executed |

## Recommendations

1. **Immediate (Before Production):**
   - Configure S3 or S3-compatible storage
   - Test media uploads with object storage
   - Verify URL generation works with S3

2. **Short Term:**
   - Create data migration script for legacy fields
   - Run migration in staging environment
   - Remove legacy path fields after validation

3. **Long Term:**
   - Consider adding CDN layer for media delivery
   - Implement image optimization/resizing
   - Add media usage analytics


## MS-01 — approved direction and local delivery

This addendum preserves the historical audit above. The following decisions guide future work.

- Extend the central registry. Organizations own business assets, with provider and location attribution for use and access. Global specialists own professional assets. Customers own personal assets, private by default. Platform media belongs to the platform.
- Require explicit authorization for cross-entity sharing and customer consent before public use of personal photographs. Permit multiple authorized assignments of reusable assets.
- Keep storage platform-managed and vendor-independent. Production vendor selection remains open. Align storage accounting with subscription ownership.
- Provide adaptive media management and reusable selection within existing workflows.

MS-01 addresses delivery only. Use photo_url for resolved photographs, logo_url and cover_image_url for branding and image_url for service imagery. Keep asset IDs for assignment. Public delivery requires active public records on the public disk. A storage URL is not access control. Sensitive submissions remain paused pending protected storage and authorized delivery.

Gallery uploads share a directory convention with caller-selected uploads. Visibility defaults to public and does not prove gallery approval. Keep the public gallery unavailable until an authorized publication signal and provider/location checks exist. Do not infer consent or publish historical uploads from paths.

### Local Windows setup

From the backend directory, inspect Get-Item -Force public/storage and its LinkType and Target. If absent, run:

    New-Item -ItemType Junction -Path public/storage -Target (Resolve-Path storage/app/public).Path

After moving a checkout, verify the junction points to this checkout. Remove only a verified obsolete link using non-recursive junction removal. Never remove the physical directory. Check APP_URL against the local backend, then confirm that GET /storage/{path} returns the registered public image bytes. Keep private assets outside the public tree.

## MS-02 — Ownership, publication and protected delivery

The media UUID remains the consumer reference. A discriminated owner with typed foreign keys preserves database referential integrity across organizations, global specialists and customers. Platform ownership is explicit. Unresolved is a quarantine classification with no ordinary manager. Uploader identity records provenance only. Provider and location narrow operational scope. Employment does not transfer professional assets.

Apply 2026_12_22_000001_secure_media_ownership.php with the migration role before enabling the new readers. The migration preserves historical identifiers, paths and timestamps. Forced RLS uses transaction-local identity and scope on the runtime connection. MediaAuthorizationService and MediaPolicy gate management, assignment, publication and sharing. Explicit read or assign grants are revocable and convey no management rights. The public published_images projection excludes sensitive metadata and requires approved publication. Revoking a private grant does not withdraw an independently authorized public publication.

New images use server-generated local disk paths. Authenticated GET /api/v1/media/{id}/file evaluates access before streaming. GET /api/v1/public/media/{id} uses publication eligibility. Generic uploads and gallery additions start private. Only approved images appear in GET /api/v1/public/providers/{provider}/gallery. Customer publication requires consent. Timeline images stay private. GET /portal/photo-timeline under the API prefix avoids the assessment timeline route. Specialist verification remains unavailable pending a complete document intake and review lifecycle.

### Historical release gate

Local read-only review found eight active public-disk files. Three professional profile references and one business logo support the proposed classification. Four active files lack reliable evidence and one deleted record has no file. No matching timeline or verification references were visible in the inspected scope. Validate with the migration role after migration. Static URLs can bypass application access checks until private or unresolved public files are secured. Block release pending review.

Run php artisan media:privacy for inspection only. After approval for a single reviewed file use php artisan media:privacy --asset=<uuid> --quarantine --sha256=<digest> and confirm interactively. Verify the digest, private access and absence at the previous public URL. If recovery is interrupted inspect both disks at the recorded path and verify the hash and database disk before retrying. Never infer publication from a file path.

MediaIsolationTest exercises migration SQL in a transaction-local scratch schema in yo_salon_test under tybuel_admin and tybuel_app. This does not replace the application migration suite. Existing feature test setup requires a test DBA to correct table ownership and fixture permissions. Keep runtime NOSUPERUSER and NOBYPASSRLS.

## MS-03 — Usage, reuse and retention

Domain fields own their presentation and assignment writes. PostgreSQL synchronizes media_usages inside each consumer transaction on insert, replacement, unlink, soft delete and hard delete. Application roles cannot write the projection directly. The composite key includes the consumer, field and media UUID. Portfolio arrays use one relationship per UUID. Gallery placements live in media_gallery_items and user avatars use users.profile_media_id. The legacy attachable pair is upload provenance and does not drive publication. Historical assignments have unknown assignment time and historical authority. New placements record transaction time and the authenticated actor where available, otherwise the database session role.

The registry covers canonical UUID references and matching legacy public paths. External links, unregistered files and arbitrary nested legacy JSON do not establish ownership or publication. Existing staff portrait mirrors are separate usages verified by specialist assignment. New onboarding writes the mirror after establishing the assignment. The asset remains Specialist-owned.

### API contracts under /api/v1

- GET /media/choices returns paginated published candidates under owner or assign-grant access. The target is checked again when assigning.
- PUT /media/placements/{target}/{id} accepts a required media_id field. Use a UUID to assign or replace, null to unlink. Targets are logo, cover, background, service, staff and testimonial. Use the provider id for logo and cover, otherwise the consumer row id. Normal organization, provider and location middleware applies.
- POST /gallery accepts either file or media_id. DELETE /gallery/{id} removes the placement in the selected provider and location. Publication still requires a separate owner decision. Existing Specialist profile, craft, portfolio and private timeline APIs retain their own field contracts.
- DELETE /media/{id} returns 409 with code media_in_use and only the usages visible to the requester if any reference survives. The database also checks hidden usage. An empty visible list does not imply the asset can be deleted.
- Removing an assign grant unlinks its dependent fields and gallery placements transactionally. Repeating an unchanged grant is a no-op. A separate owner publication remains under owner control.

### Recovery and verification

Uploads register a rollback callback before writing generated paths. Soft deletion retains bytes. A failed placement after an independently committed upload may leave an unassigned managed asset. Run php artisan media:inspect-usage for read-only storage review. Treat unregistered images as candidates requiring independent reference checks. No automated purge is configured. Before any physical removal confirm authorization, zero usages, no shared paths, legacy references or recovery obligations.

Run php tests/Integration/MediaLifecycle.php from backend only against the guarded development instance. Synthetic database changes roll back. Runtime checks use the restricted connection and a disposable storage directory. The probe expects the development logo, its business owner, and multiple organizations.
