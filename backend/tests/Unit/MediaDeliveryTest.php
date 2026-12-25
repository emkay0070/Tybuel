<?php

namespace Tests\Unit;

use App\Models\Media;
use App\Models\Specialist;
use App\Models\Service;
use App\Models\Staff;
use App\Services\MediaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MediaDeliveryTest extends TestCase
{
    public function test_public_photo_and_service_use_the_disk_url(): void
    {
        $media = new Media(['disk' => 'public', 'path' => 'photos/a.jpg', 'visibility' => 'public']);
        $media->published_at = now();
        $professional = new Specialist(['photo_media_id' => '018ea2f0-697a-7a07-9b0e-16cadc412014']);
        $professional->setRelation('photoMedia', $media);
        $service = new Service(['image_media_id' => $professional->photo_media_id]);
        $service->setRelation('imageMedia', $media);
        $this->assertStringEndsWith('/storage/photos/a.jpg', $professional->photo_url);
        $this->assertSame($professional->photo_url, $service->image_url);
    }

    public function test_restricted_deleted_or_missing_references_never_fall_back_to_a_stale_path(): void
    {
        $professional = new Specialist(['photo_media_id' => '018ea2f0-697a-7a07-9b0e-16cadc412014', 'photo' => 'old.jpg']);
        foreach (['private', 'authenticated', 'public'] as $visibility) {
            $media = new Media(['disk' => 'public', 'visibility' => $visibility, 'path' => 'old.jpg']);
            if ($visibility === 'public') {
                $media->setRawAttributes(['visibility' => 'public', 'disk' => 'public', 'deleted_at' => '2026-01-01']);
            }
            $professional->setRelation('photoMedia', $media);
            $this->assertNull($professional->photo_url);
        }
        $professional->photo_media_id = null;
        $professional->photo = null;
        $professional->setRelation('photoMedia', null);
        $this->assertNull($professional->photo_url);
        $this->assertNull((new Media(['visibility' => 'public', 'disk' => 'local']))->url);
    }

    public function test_legacy_paths_and_absent_photos(): void
    {
        $this->assertNull((new Specialist())->photo_url);
        $this->assertSame('https://example.org/a.jpg', (new Specialist(['profile_image' => 'https://example.org/a.jpg']))->photo_url);
        $this->assertStringEndsWith('/storage/old.jpg', (new Staff(['photo' => '/storage/old.jpg']))->photo_url);
        $this->assertNull(Media::legacyImageUrl('../private/a.jpg'));
    }

    public function test_private_upload_is_rejected_before_public_storage(): void
    {
        $this->expectException(ValidationException::class);
        app(MediaService::class)->upload(UploadedFile::fake()->create('test.jpg'), ['visibility' => 'private', 'disk'=>'public']);
    }

    public function test_invalid_uploads_fail_before_any_storage(): void
    {
        $service = app(MediaService::class);
        foreach (['data:image/jpeg;base64,??','data:image/svg+xml;base64,PHN2Zz4=',
            'data:image/png;base64,'.base64_encode('plain text')] as $value) {
            try {
                $service->uploadFromBase64($value);
                $this->fail('Invalid data accepted');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $this->expectException(ValidationException::class);
        $service->upload(UploadedFile::fake()->create('a.png'), ['directory'=>'../private']);
    }

    public function test_unpublished_images_are_not_delivered(): void
    {
        $media = new Media(['visibility'=>'public','disk'=>'public','path'=>'unapproved.jpg']);
        $this->assertNull($media->url);
        $media->id = '018ea2f0-697a-7a07-9b0e-16cadc412014';
        $media->disk = 'local';
        $media->published_at = now();
        $this->assertStringEndsWith('/api/v1/public/media/'.$media->id,$media->url);
        $this->assertArrayNotHasKey('path',$media->toArray());
    }
}
