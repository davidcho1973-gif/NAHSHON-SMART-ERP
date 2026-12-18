<?php

namespace App\Http\Controllers;

use App\Models\CadCapturePhoto;
use App\Models\CadDrawing;
use App\Models\CadPipeSegment;
use App\Services\Drawings\CadCaptureService;
use Illuminate\Http\Request;

class CadCaptureController extends Controller
{
    public function context(Request $request, CadDrawing $drawing, CadCaptureService $captures)
    {
        $data = $request->validate(['revision' => 'required|integer|min:1']);

        return response()->json($captures->context($drawing, $data['revision']));
    }

    public function point(Request $request, CadDrawing $drawing, CadCaptureService $captures)
    {
        return response()->json($captures->register($drawing, $request->all(), false), 201);
    }

    public function segment(Request $request, CadDrawing $drawing, CadCaptureService $captures)
    {
        return response()->json($captures->register($drawing, $request->all(), true), 201);
    }

    public function upload(Request $request, CadDrawing $drawing, CadCaptureService $captures)
    {
        $request->validate(['file' => 'required|file|max:25600']);

        return response()->json($captures->upload($drawing, $request->all(), $request->file('file')), 201);
    }

    public function observe(Request $request, CadDrawing $drawing, CadPipeSegment $segment, CadCaptureService $captures)
    {
        return response()->json($captures->observe($drawing, $segment, $request->all()));
    }

    public function history(Request $request, CadDrawing $drawing, CadPipeSegment $segment, CadCaptureService $captures)
    {
        $data = $request->validate(['beforeVersion' => 'nullable|integer|min:2']);

        return response()->json($captures->history($drawing, $segment, $data['beforeVersion'] ?? null));
    }

    public function image(CadDrawing $drawing, CadCapturePhoto $photo, CadCaptureService $captures)
    {
        return $captures->media($drawing, $photo, false);
    }

    public function original(CadDrawing $drawing, CadCapturePhoto $photo, CadCaptureService $captures)
    {
        return $captures->media($drawing, $photo, true);
    }
}
