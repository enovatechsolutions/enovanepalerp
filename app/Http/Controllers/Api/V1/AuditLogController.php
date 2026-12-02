<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AuditLog::with('user:id,name,email')->orderByDesc('id');

        if ($request->filled('event')) {
            $query->where('event', 'like', '%'.$request->string('event')->toString().'%');
        }

        return response()->json($query->paginate(25));
    }
}
