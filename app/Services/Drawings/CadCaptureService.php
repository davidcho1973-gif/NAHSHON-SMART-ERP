<?php

namespace App\Services\Drawings;

use App\Models\CadCapturePhoto;
use App\Models\CadCapturePoint;
use App\Models\CadDrawing;
use App\Models\CadDrawingRevision;
use App\Models\CadPipeObservation;
use App\Models\CadPipeSegment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Installation observations have one append-only source; they never approve quantities or inspections. */
class CadCaptureService
{
    public const MAX_BYTES = 25 * 1024 * 1024;

    public const MAX_WIDTH = 8192;

    public function __construct(private CadDrawingService $cad, private CadWorkflowService $workflow) {}

    public function context(CadDrawing $drawing, int $revision): array
    {
        $this->cad->access(auth()->user(), $drawing);
        $source = $drawing->revisions()->where('revision', $revision)->firstOrFail();
        $eligible = $drawing->revisions()->where('revision', '<=', $revision)->select('id');
        $points = CadCapturePoint::where('cad_drawing_id', $drawing->id)->whereIn('cad_drawing_revision_id', $eligible)->with('location')->get();
        $segments = CadPipeSegment::where('cad_drawing_id', $drawing->id)->whereIn('cad_drawing_revision_id', $eligible)->with(['location', 'observations' => fn ($q) => $q->where('version', function ($latest) use ($eligible): void {
            $latest->selectRaw('MAX(prior.version)')->from('cad_pipe_observations as prior')->whereColumn('prior.cad_pipe_segment_id', 'cad_pipe_observations.cad_pipe_segment_id')->whereIn('prior.cad_drawing_revision_id', $eligible);
        })->with('revision', 'creator')])->get();
        $photos = CadCapturePhoto::where('cad_drawing_id', $drawing->id)->whereIn('cad_drawing_revision_id', $eligible)->orderByDesc('captured_at')->get();

        return ['revision' => $revision, 'canManage' => (int) $drawing->revision === $revision && $this->cad->canManage(auth()->user()),
            'points' => $points->map(fn ($p) => $this->locationRow($p, $source))->all(),
            'captures' => $photos->map(fn ($p) => $this->photoRow($p))->all(),
            'segments' => $segments->map(fn ($s) => $this->segmentRow($s, $source))->all()];
    }

    public function register(CadDrawing $drawing, array $input, bool $segment): array
    {
        $this->cad->access(auth()->user(), $drawing, true);
        $data = Validator::make($input, ['id' => 'required|uuid', 'revision' => 'required|integer|min:1', 'markupId' => 'required|string|max:80', 'title' => 'required|string|max:120'])->validate();
        $data['title'] = trim($data['title']);
        abort_unless($data['title'] !== '', 422, '위치 이름을 입력하세요.');

        return DB::transaction(function () use ($drawing, $data, $segment): array {
            $drawing = CadDrawing::whereKey($drawing->id)->lockForUpdate()->firstOrFail();
            $source = $this->current($drawing, (int) $data['revision']);
            $mark = $this->mark($source, $data['markupId']);
            abort_unless($mark && ($segment ? in_array($mark['kind'], ['route', 'pen'], true) : $mark['kind'] === 'pin'), 422, $segment ? '배관 구간은 저장된 경로 또는 선 표시를 선택하세요.' : '촬영 지점은 저장된 핀 표시를 선택하세요.');
            $location = $this->workflow->location($drawing, $data['revision'], $data['markupId']);
            $class = $segment ? CadPipeSegment::class : CadCapturePoint::class;
            $existing = $class::find($data['id']);
            if ($existing) {
                abort_unless((int) $existing->created_by === (int) auth()->id() && (int) $existing->cad_drawing_id === (int) $drawing->id && $existing->cad_location_id === $location->id && $existing->title === $data['title'], 409, '등록 번호가 다른 위치에 사용되었습니다.');
                $this->unchanged($existing, $source);
            } else {
                $existing = $class::where('cad_location_id', $location->id)->first();
                if ($existing) {
                    $this->unchanged($existing, $source);
                    abort_unless($existing->title === $data['title'], 409, '이미 등록된 위치입니다. 목록에서 선택하세요.');
                } else {
                    $existing = $class::create(['id' => $data['id'], 'cad_drawing_id' => $drawing->id, 'cad_location_id' => $location->id, 'cad_drawing_revision_id' => $source->id,
                        'title' => $data['title'], 'geometry_hash' => $this->geometryHash($mark, $source), 'created_by' => auth()->id(), 'created_at' => now()]);
                    $this->workflow->event($drawing, $location, $segment ? 'pipe_registered' : 'capture_point_registered', ['id' => $existing->id, 'revision' => $source->revision]);
                }
            }

            return $segment ? $this->segmentRow($existing, $source) : $this->locationRow($existing, $source);
        });
    }

    public function upload(CadDrawing $drawing, array $input, UploadedFile $file): array
    {
        $this->cad->access(auth()->user(), $drawing, true);
        $data = Validator::make($input + ['file' => $file], ['id' => 'required|uuid', 'revision' => 'required|integer|min:1', 'pointId' => 'required|uuid',
            'capturedAt' => 'required|date_format:Y-m-d\TH:i', 'timeZone' => 'required|timezone:all', 'file' => 'required|file|mimetypes:image/jpeg|max:25600'])->validate();
        $captured = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['capturedAt'], $data['timeZone']);
        abort_unless($captured->format('Y-m-d\TH:i') === $data['capturedAt'] && $captured->lessThanOrEqualTo(now()->addMinutes(5)), 422, '촬영 시각과 시간대를 확인하세요. 미래 또는 존재하지 않는 시각은 등록할 수 없습니다.');
        $this->unambiguousTime($captured, $data['timeZone']);
        $captured = $captured->utc();
        $info = @getimagesize($file->getRealPath());
        abort_unless($info && $info[2] === IMAGETYPE_JPEG && $info[0] === 2 * $info[1] && $info[0] >= 1024 && $info[0] <= self::MAX_WIDTH, 422, '2:1 구면 파노라마 JPG를 사용하세요. 가로 1,024~8,192px, 최대 25MB입니다. 카메라 앱에서 크기를 줄여 내보낼 수 있습니다.');
        $sha = hash_file('sha256', $file->getRealPath());
        $paths = [];
        $disk = $drawing->disk;
        abort_if($disk === 'public' || (app()->environment('production') && config("filesystems.disks.$disk.driver") === 'local'), 503, '영구 비공개 저장소가 필요합니다.');
        try {
            return DB::transaction(function () use ($drawing, $data, $file, $captured, $info, $sha, $disk, &$paths): array {
                $drawing = CadDrawing::whereKey($drawing->id)->lockForUpdate()->firstOrFail();
                $source = $this->current($drawing, (int) $data['revision']);
                $point = CadCapturePoint::where('cad_drawing_id', $drawing->id)->findOrFail($data['pointId']);
                $this->unchanged($point, $source);
                $existing = CadCapturePhoto::find($data['id']);
                if ($existing) {
                    abort_unless((int) $existing->created_by === (int) auth()->id() && $existing->cad_capture_point_id === $point->id && $existing->sha256 === $sha && $existing->captured_at->equalTo($captured) && $existing->time_zone === $data['timeZone'], 409, '촬영 번호가 다른 자료에 사용되었습니다.');

                    return $this->photoRow($existing);
                }
                $existing = CadCapturePhoto::where('cad_capture_point_id', $point->id)->where('sha256', $sha)->where('captured_at', $captured->toIso8601String())->first();
                if ($existing) {
                    abort_unless($existing->time_zone === $data['timeZone'], 409, '같은 촬영의 시간대가 다릅니다. 기존 촬영을 확인하세요.');

                    return $this->photoRow($existing);
                }
                $preview = $this->preview($file, $info[0], $info[1]);
                $base = 'cad/'.$drawing->id.'/capture/'.Str::uuid();
                $paths = [$base.'/original.jpg', $base.'/view.jpg'];
                $original = fopen($file->getRealPath(), 'rb');
                try {
                    abort_unless(Storage::disk($disk)->put($paths[0], $original, ['visibility' => 'private']), 503, '원본 사진을 저장하지 못했습니다.');
                    abort_unless(Storage::disk($disk)->put($paths[1], $preview, ['visibility' => 'private']), 503, '화면용 사진을 저장하지 못했습니다.');
                } finally {
                    if (is_resource($original)) {
                        fclose($original);
                    }
                    fclose($preview);
                }
                $photo = CadCapturePhoto::create(['id' => $data['id'], 'cad_drawing_id' => $drawing->id, 'cad_capture_point_id' => $point->id, 'cad_drawing_revision_id' => $source->id,
                    'captured_at' => $captured, 'time_zone' => $data['timeZone'], 'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
                    'disk' => $disk, 'original_path' => $paths[0], 'image_path' => $paths[1], 'sha256' => $sha, 'byte_size' => $file->getSize(), 'width' => $info[0], 'height' => $info[1], 'created_by' => auth()->id(), 'created_at' => now()]);
                $this->workflow->event($drawing, $point->location, 'capture_uploaded', ['id' => $photo->id, 'sha256' => $sha, 'revision' => $source->revision]);

                return $this->photoRow($photo);
            });
        } catch (\Throwable $e) {
            if ($paths) {
                Storage::disk($disk)->delete($paths);
            }
            throw $e;
        }
    }

    public function observe(CadDrawing $drawing, CadPipeSegment $segment, array $input): array
    {
        $this->cad->access(auth()->user(), $drawing, true);
        abort_unless((int) $segment->cad_drawing_id === (int) $drawing->id, 404);
        $data = Validator::make($input, ['requestKey' => 'required|uuid', 'revision' => 'required|integer|min:1', 'version' => 'required|integer|min:1',
            'status' => ['required', Rule::in(['installed', 'not_installed', 'unknown'])], 'captureId' => 'nullable|uuid', 'yaw' => 'nullable|numeric|between:-180,180', 'pitch' => 'nullable|numeric|between:-90,90',
            'observedOn' => 'required|date_format:Y-m-d', 'note' => 'required|string|max:2000', 'reviewed' => 'required|accepted'])->validate();
        $data['note'] = trim($data['note']);
        abort_unless($data['note'] !== '', 422, '확인 내용 또는 정정 사유를 입력하세요.');
        foreach (['captureId', 'yaw', 'pitch'] as $field) {
            $data[$field] ??= null;
        }
        foreach (['yaw', 'pitch'] as $field) {
            if ($data[$field] !== null) {
                $data[$field] = (float) $data[$field];
            }
        }
        $data['revision'] = (int) $data['revision'];
        $data['version'] = (int) $data['version'];
        $data['reviewed'] = true;
        ksort($data);
        $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($drawing, $segment, $data, $fingerprint): array {
            $drawing = CadDrawing::whereKey($drawing->id)->lockForUpdate()->firstOrFail();
            $segment = CadPipeSegment::whereKey($segment->id)->lockForUpdate()->firstOrFail();
            $source = $this->current($drawing, $data['revision']);
            $this->unchanged($segment, $source);
            $prior = CadPipeObservation::find($data['requestKey']);
            if ($prior) {
                abort_unless($prior->cad_pipe_segment_id === $segment->id && (int) $prior->created_by === (int) auth()->id() && hash_equals($prior->fingerprint, $fingerprint), 409, '처리 번호가 다른 확인에 사용되었습니다.');

                return $this->segmentRow($segment, $source);
            }
            $latest = $segment->observations()->first();
            $version = (int) ($latest?->version ?? 1);
            abort_unless($version === $data['version'], 409, '다른 담당자가 상태를 변경했습니다. 새로고침 후 확인하세요.');
            abort_if($latest && $data['observedOn'] < $latest->observed_on->toDateString(), 422, '이전 날짜의 사진으로 최신 설치 상태를 덮어쓸 수 없습니다. 마지막 확인일 이후의 촬영을 선택하세요.');
            $photo = $data['captureId'] ? CadCapturePhoto::where('cad_drawing_id', $drawing->id)->findOrFail($data['captureId']) : null;
            if ($photo) {
                $this->unchanged($photo->point, $source);
                abort_unless($data['yaw'] !== null && $data['pitch'] !== null, 422, '사진 속 배관을 바라보는 방향을 지정하세요.');
                abort_unless($data['observedOn'] === $photo->captured_at->setTimezone($photo->time_zone)->format('Y-m-d'), 422, '설치 확인일은 증빙 사진의 현장 촬영일과 같아야 합니다.');
            } else {
                abort_unless($data['status'] === 'unknown' && $data['yaw'] === null && $data['pitch'] === null, 422, '설치 완료·미설치 확인에는 해당 도면의 촬영 사진이 필요합니다.');
                abort_unless($data['observedOn'] <= now()->format('Y-m-d'), 422, '미래 확인일은 입력할 수 없습니다.');
            }
            CadPipeObservation::create(['id' => $data['requestKey'], 'cad_pipe_segment_id' => $segment->id, 'cad_drawing_revision_id' => $source->id, 'cad_capture_photo_id' => $photo?->id,
                'version' => $version + 1, 'status' => $data['status'], 'yaw' => $data['yaw'], 'pitch' => $data['pitch'], 'observed_on' => $data['observedOn'], 'note' => $data['note'], 'fingerprint' => $fingerprint, 'created_by' => auth()->id(), 'created_at' => now()]);
            $this->workflow->event($drawing, $segment->location, 'pipe_observed', ['observationId' => $data['requestKey'], 'segmentId' => $segment->id, 'version' => $version + 1, 'status' => $data['status']]);

            return $this->segmentRow($segment, $source);
        });
    }

    public function history(CadDrawing $drawing, CadPipeSegment $segment, ?int $beforeVersion = null): array
    {
        $this->cad->access(auth()->user(), $drawing);
        abort_unless((int) $segment->cad_drawing_id === (int) $drawing->id, 404);

        $rows = $segment->observations()->when($beforeVersion, fn ($q) => $q->where('version', '<', $beforeVersion))->with('revision', 'creator')->limit(101)->get();
        $items = $rows->take(100);

        return ['items' => $items->map(fn ($o) => $this->observationRow($o))->all(), 'nextBeforeVersion' => $rows->count() > 100 ? (int) $items->last()->version : null];
    }

    public function media(CadDrawing $drawing, CadCapturePhoto $photo, bool $original)
    {
        $this->cad->access(auth()->user(), $drawing, false, $original);
        abort_unless((int) $photo->cad_drawing_id === (int) $drawing->id, 404);
        $stream = Storage::disk($photo->disk)->readStream($original ? $photo->original_path : $photo->image_path);
        abort_unless(is_resource($stream), 404, '사진 파일을 찾을 수 없습니다.');

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, ['Content-Type' => 'image/jpeg', 'Content-Disposition' => ($original ? 'attachment' : 'inline').'; filename="capture-'.$photo->id.'.jpg"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function current(CadDrawing $drawing, int $revision): CadDrawingRevision
    {
        abort_unless((int) $drawing->revision === $revision, 409, '저장된 최신 도면에서 등록·확인하세요.');

        return $drawing->revisions()->where('revision', $revision)->firstOrFail();
    }

    private function mark(CadDrawingRevision $source, string $id): ?array
    {
        return collect($source->markups ?? [])->firstWhere('id', $id);
    }

    private function geometryHash(array $mark, CadDrawingRevision $source): string
    {
        // Cosmetic labels/colors may change; a location's geometry cannot silently move its evidence.
        $geometry = ['drawingSha256' => $source->sha256, 'kind' => $mark['kind'], 'points' => array_map(fn ($p) => ['x' => (float) $p['x'], 'y' => (float) $p['y']], $mark['points'])];

        return hash('sha256', json_encode($geometry, JSON_THROW_ON_ERROR));
    }

    private function locationRow(Model $row, CadDrawingRevision $source): array
    {
        $mark = $this->mark($source, $row->location->markup_id);

        return ['id' => $row->id, 'markupId' => $row->location->markup_id, 'title' => $row->title, 'present' => $mark !== null,
            'needsReview' => ! $mark || ! hash_equals($row->geometry_hash, $this->geometryHash($mark, $source))];
    }

    private function unchanged(Model $row, CadDrawingRevision $source): void
    {
        abort_if($this->locationRow($row, $source)['needsReview'], 409, '등록 후 도면 위치가 변경·삭제되었습니다. 새 표시를 만들어 다시 등록하세요. 이전 촬영과 확인 이력은 보존됩니다.');
    }

    private function photoRow(CadCapturePhoto $photo): array
    {
        $base = '/admin-api/cad/'.$photo->cad_drawing_id.'/capture/photos/'.$photo->id;

        return ['id' => $photo->id, 'pointId' => $photo->cad_capture_point_id, 'capturedAt' => $photo->captured_at->utc()->toIso8601String(),
            'capturedLocal' => $photo->captured_at->setTimezone($photo->time_zone)->format('Y-m-d\TH:i'), 'timeZone' => $photo->time_zone,
            'imageUrl' => $base.'/image', 'originalUrl' => $this->cad->canExport(auth()->user()) ? $base.'/original' : null,
            'width' => (int) $photo->width, 'height' => (int) $photo->height, 'sha256' => $photo->sha256, 'originalName' => $photo->original_name];
    }

    private function segmentRow(CadPipeSegment $segment, CadDrawingRevision $source): array
    {
        $row = $this->locationRow($segment, $source);
        $observation = $segment->relationLoaded('observations') ? $segment->observations->first() : $segment->observations()->whereIn('cad_drawing_revision_id', $source->drawing->revisions()->where('revision', '<=', $source->revision)->select('id'))->with('revision', 'creator')->first();
        $state = $observation ? $this->observationRow($observation) : ['status' => 'unknown', 'version' => 1, 'captureId' => null, 'yaw' => null, 'pitch' => null, 'note' => '', 'observedOn' => null, 'confirmedBy' => null, 'confirmedAt' => null];
        unset($state['id']);

        return $row + $state;
    }

    private function observationRow(CadPipeObservation $row): array
    {
        return ['id' => $row->id, 'status' => $row->status, 'version' => (int) $row->version, 'revision' => (int) $row->revision->revision,
            'captureId' => $row->cad_capture_photo_id, 'yaw' => $row->yaw === null ? null : (float) $row->yaw, 'pitch' => $row->pitch === null ? null : (float) $row->pitch,
            'note' => $row->note, 'observedOn' => $row->observed_on->toDateString(), 'confirmedBy' => $row->creator?->name, 'confirmedAt' => $row->created_at->toIso8601String()];
    }

    private function unambiguousTime(CarbonImmutable $value, string $zone): void
    {
        $transitions = (new \DateTimeZone($zone))->getTransitions($value->timestamp - 86400, $value->timestamp + 86400);
        $offsets = array_unique(array_column($transitions ?: [], 'offset'));
        $wall = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $value->format('Y-m-d\TH:i'), 'UTC')->timestamp;
        $matches = 0;
        foreach ($offsets as $offset) {
            if (CarbonImmutable::createFromTimestampUTC($wall - $offset)->setTimezone($zone)->format('Y-m-d\TH:i') === $value->format('Y-m-d\TH:i')) {
                $matches++;
            }
        }
        abort_if($matches > 1, 422, '서머타임 종료로 두 번 존재하는 시각입니다. UTC 시간대를 선택하고 실제 UTC 촬영 시각을 입력하세요.');
    }

    private function preview(UploadedFile $file, int $width, int $height)
    {
        abort_unless(function_exists('imagecreatefromjpeg'), 503, '서버 이미지 처리 기능을 사용할 수 없습니다.');
        $outWidth = min(4096, $width);
        $outHeight = (int) ($outWidth / 2);
        $required = $width * $height * 5 + $outWidth * $outHeight * 5 + 32 * 1024 * 1024;
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        $container = app(CadConversionBudget::class)->memory();
        abort_if(($limit > 0 && $required > $limit - memory_get_usage(true)) || ($container && $required > $container['limit'] - $container['used'] - 64 * 1024 * 1024), 422, '현재 서버에서 처리하기 큰 사진입니다. 가로 4,096px로 내보내 다시 등록하세요.');
        $source = @imagecreatefromjpeg($file->getRealPath());
        abort_unless($source, 422, '완전한 JPG 파일을 읽을 수 없습니다.');
        $target = imagecreatetruecolor($outWidth, $outHeight);
        $stream = tmpfile();
        try {
            abort_unless($target && $stream && imagecopyresampled($target, $source, 0, 0, 0, 0, $outWidth, $outHeight, $width, $height) && imagejpeg($target, $stream, 88), 503, '화면용 사진 생성에 실패했습니다.');
            rewind($stream);

            return $stream;
        } catch (\Throwable $e) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw $e;
        } finally {
            unset($source, $target);
        }
    }
}
