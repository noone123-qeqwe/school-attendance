<?php

namespace Tests\Feature;

use App\Models\PeerVouchRequest;
use App\Models\User;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceMatcherProcess;
use App\Services\LiveProfileFaceMatcher;
use App\Services\PeerFaceVerifier;
use App\Services\ProfileFaceEnrollmentService;
use Mockery\MockInterface;
use Tests\TestCase;

class FaceContextPadTest extends TestCase
{
    /** @return array<string, mixed> the request sent to the matcher for this account */
    private function requestFor(int $id): array
    {
        config([
            'face_match.attendance_pad_model' => __FILE__,
            'face_match.detector_model' => __FILE__,
            'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_threshold' => 0.90,
        ]);
        $sent = [];
        $this->mock(FaceMatcherProcess::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('run')->once()->andReturnUsing(function (array $payload) use (&$sent): array {
                $sent = $payload;

                return ['ok' => false, 'code' => 'LIVENESS_FAILED'];
            });
        });
        $image = imagecreatetruecolor(120, 120);
        for ($i = 0; $i < 120; $i++) {
            imageline($image, $i, 0, 119 - $i, 119, imagecolorallocate($image, $i * 2, 255 - $i, ($i * 37) % 256));
        }
        ob_start();
        imagejpeg($image, null, 85);
        $frame = 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());

        app(LiveProfileFaceMatcher::class)->extractAttendanceChunk(
            (new User())->forceFill(['id' => $id]),
            [0 => $frame],
            array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'front')
        );

        return $sent;
    }

    public function test_only_listed_accounts_use_the_two_model_check_at_the_same_limit(): void
    {
        $models = ['v2' => __FILE__, 'v1se' => __FILE__];
        config(['face_match.context_pad_models' => $models, 'face_match.context_pad_user_ids' => '41, 42']);

        $listed = $this->requestFor(42);
        $this->assertSame($models, $listed['pad_context_models']);
        $this->assertSame(0.90, $listed['pad_threshold']);

        foreach ([4, 2, 421] as $other) {
            $this->assertArrayNotHasKey('pad_context_models', $this->requestFor($other));
        }
    }

    public function test_everyone_uses_the_two_model_check_by_default(): void
    {
        $this->assertSame('*', config('face_match.context_pad_user_ids'));
    }

    public function test_a_star_lists_every_account(): void
    {
        $models = ['v2' => __FILE__, 'v1se' => __FILE__];
        config(['face_match.context_pad_models' => $models, 'face_match.context_pad_user_ids' => '*']);

        foreach ([2, 42, 421] as $id) {
            $this->assertSame($models, $this->requestFor($id)['pad_context_models']);
        }
    }

    public function test_registration_uses_the_same_live_person_check_as_sign_in(): void
    {
        config([
            'face_match.context_pad_models' => ['v2' => __FILE__, 'v1se' => __FILE__],
            'face_match.context_pad_user_ids' => '42',
        ]);

        foreach ([42, 7] as $id) {
            $keys = array_flip(['pad_model', 'pad_threshold', 'pad_context_models']);
            $signIn = array_intersect_key($this->requestFor($id), $keys);
            $registration = $this->registrationRequestFor($id);

            $this->assertSame('enroll_frontal', $registration['mode']);
            $this->assertSame(0.90, $registration['pad_threshold']);
            $this->assertEquals($signIn, array_intersect_key($registration, $keys));
            $this->assertSame($id === 42, isset($registration['pad_context_models']));
        }
    }

    public function test_peer_snap_uses_the_same_live_person_check_with_its_own_limit(): void
    {
        $models = ['v2' => __FILE__, 'v1se' => __FILE__];
        config([
            'face_match.context_pad_models' => $models,
            'face_match.context_pad_user_ids' => '42',
            'peer_snap.pad_threshold' => 0.95,
        ]);

        foreach ([42 => $models, 7 => null] as $id => $expected) {
            $payload = (new \ReflectionMethod(PeerFaceVerifier::class, 'localRequest'))->invoke(
                app(PeerFaceVerifier::class),
                (new PeerVouchRequest())->forceFill(['challenge' => 'front']),
                (new User())->forceFill(['id' => $id]),
                ['ZnJhbWU=']
            );
            $this->assertSame('peer_snap', $payload['mode']);
            $this->assertSame(0.95, $payload['pad_threshold']);
            $this->assertSame($expected, $payload['pad_context_models'] ?? null);
            $this->assertArrayHasKey('pad_model', $payload);
        }
    }

    /** @return array<string, mixed> the request registration sends to the matcher for this account */
    private function registrationRequestFor(int $id): array
    {
        $sent = [];
        $this->mock(FaceMatcherProcess::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('run')->once()->andReturnUsing(function (array $payload) use (&$sent): array {
                $sent = $payload;

                return ['valid' => false, 'code' => 'LIVENESS_FAILED'];
            });
        });
        $image = imagecreatetruecolor(120, 120);
        ob_start();
        imagejpeg($image, null, 85);
        $view = (string) ob_get_clean();

        app(ProfileFaceEnrollmentService::class)->validateViews([$view, $view, $view], (new User())->forceFill(['id' => $id]));

        return $sent;
    }

    public function test_a_listed_account_falls_back_to_the_current_model_when_files_are_missing(): void
    {
        config([
            'face_match.context_pad_models' => ['v2' => __FILE__, 'v1se' => '/missing.onnx'],
            'face_match.context_pad_user_ids' => '42',
        ]);

        $request = $this->requestFor(42);
        $this->assertArrayNotHasKey('pad_context_models', $request);
        $this->assertSame(__FILE__, $request['pad_model']);
    }

    public function test_an_empty_list_turns_it_off(): void
    {
        config(['face_match.context_pad_models' => ['v2' => __FILE__, 'v1se' => __FILE__], 'face_match.context_pad_user_ids' => '']);

        $this->assertArrayNotHasKey('pad_context_models', $this->requestFor(42));
    }
}
