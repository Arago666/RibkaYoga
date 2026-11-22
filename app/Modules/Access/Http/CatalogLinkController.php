<?php

namespace App\Modules\Access\Http;

use App\Modules\Access\CatalogLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogLinkController
{
    public function __construct(private CatalogLinks $links) {}

    public function issue(Request $request): JsonResponse
    {
        $code = $this->links->issue($request->user(), (bool) $request->session()->get('mini_app'));

        return response()->json(['code' => $code])->header('Cache-Control', 'private, no-store');
    }

    public function redeem(Request $request): array
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/\A[a-zA-Z0-9]{24}\z/']]);
        $miniApp = (bool) $request->session()->get('mini_app');
        $this->links->redeem($request->user(), $data['code'], $miniApp);

        return $this->links->describe($request->user(), $miniApp);
    }

    public function revoke(Request $request, int $id): array
    {
        $this->links->revoke($request->user(), $id);

        return $this->links->describe($request->user(), (bool) $request->session()->get('mini_app'));
    }
}
