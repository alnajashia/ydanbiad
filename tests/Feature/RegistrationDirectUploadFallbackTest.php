<?php

use App\Features\Users\Infrastructure\Persistence\Models\PhoneVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('presign with incomplete R2 config falls back instead of a generic 500', function () {
    config([
        'filesystems.uploads_disk' => 'r2',
        'filesystems.disks.r2.key' => null,
        'filesystems.disks.r2.secret' => null,
        'filesystems.disks.r2.bucket' => null,
        'filesystems.disks.r2.endpoint' => null,
    ]);

    PhoneVerification::factory()->create([
        'phone' => '777123456',
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(15),
        'last_sent_at' => now()->subMinutes(20),
        'verification_token_hash' => Hash::make('token-123'),
        'token_expires_at' => now()->addMinutes(15),
        'verified_at' => now(),
    ]);

    $this->postJson('/api/uploads/presign-registration', [
        'phone' => '777123456',
        'phone_verification_token' => 'token-123',
        'content_type' => 'image/jpeg',
        'file_size' => 1000,
    ])->assertStatus(400)
        ->assertJsonPath('direct_upload', false);
});
