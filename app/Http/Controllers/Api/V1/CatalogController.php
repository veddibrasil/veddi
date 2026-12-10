<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\ExternalApi\ApiCatalog;
use App\Services\ExternalApi\ApiContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Cardápio: categorias, produtos, opções e disponibilidade por filial. */
class CatalogController extends ApiController
{
    public function __construct(private ApiContext $context, private ApiCatalog $catalog) {}

    /** Cardápio completo da filial; responde 304 quando o If-None-Match bate com a versão. */
    public function menu(Request $request, string $branch): JsonResponse|Response
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100'], 'category_id' => ['nullable', 'integer']]);
        $branch = $this->context->branch($branch);

        if (filled($request->query('q'))) {
            return $this->data($this->catalog->search($branch, (string) $request->query('q'), $request->integer('category_id') ?: null, 50));
        }

        $menu = $this->catalog->served($branch);
        $etag = '"'.$menu['version'].'"';

        if (in_array($etag, $request->getETags(), true)) {
            return response()->noContent(304)->setEtag($menu['version']);
        }

        return $this->data($menu, headers: ['ETag' => $etag, 'Cache-Control' => 'private, max-age=0, must-revalidate']);
    }

    public function categories(Request $request): JsonResponse
    {
        $request->validate(['branch_id' => ['nullable', 'integer']]);

        return $this->data($this->catalog->categories($this->context->optionalBranch($request->query('branch_id'))));
    }

    public function category(Request $request, string $category): JsonResponse
    {
        $request->validate(['branch_id' => ['nullable', 'integer']]);

        return $this->data($this->catalog->category((int) $category, $this->context->optionalBranch($request->query('branch_id'))));
    }

    public function products(Request $request): JsonResponse
    {
        $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'available' => ['nullable', 'in:true,false,1,0'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $available = $request->has('available') ? filter_var($request->query('available'), FILTER_VALIDATE_BOOLEAN) : null;

        return $this->paginated($this->catalog->products(
            $this->context->optionalBranch($request->query('branch_id')),
            $request->integer('category_id') ?: null,
            $request->query('q'),
            $available,
            $request->integer('per_page', 50),
            $request->integer('page', 1),
        ));
    }

    public function product(Request $request, string $product): JsonResponse
    {
        $request->validate(['branch_id' => ['nullable', 'integer']]);

        return $this->data($this->catalog->product((int) $product, $this->context->optionalBranch($request->query('branch_id'))));
    }

    public function availability(string $product): JsonResponse
    {
        return $this->data($this->catalog->availability((int) $product));
    }

    public function optionGroups(string $product): JsonResponse
    {
        return $this->data($this->catalog->optionGroups((int) $product));
    }
}
