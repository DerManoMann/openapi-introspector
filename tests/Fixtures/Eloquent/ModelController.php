<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent;

use OpenApi\Spec as OA;

class ModelController
{
    #[OA\Operation\Get(path: '/members', operationId: 'getMember', responses: [new OA\Response(response: 200, description: 'OK', content: new OA\Schema(ref: Member::class))])]
    public function member(): void
    {
    }

    #[OA\Operation\Get(path: '/articles', operationId: 'getArticle', responses: [new OA\Response(response: 200, description: 'OK', content: new OA\Schema(ref: Article::class))])]
    public function article(): void
    {
    }

    #[OA\Operation\Get(path: '/described', operationId: 'getDescribed', responses: [new OA\Response(response: 200, description: 'OK', content: new OA\Schema(ref: Described::class))])]
    public function described(): void
    {
    }

    #[OA\Operation\Get(path: '/bare', operationId: 'getBare', responses: [new OA\Response(response: 200, description: 'OK', content: new OA\Schema(ref: Bare::class))])]
    public function bare(): void
    {
    }

    #[OA\Operation\Get(path: '/broken', operationId: 'getBroken', responses: [new OA\Response(response: 200, description: 'OK', content: new OA\Schema(ref: Broken::class))])]
    public function broken(): void
    {
    }
}
