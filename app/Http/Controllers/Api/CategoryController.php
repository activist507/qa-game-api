<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CategoryController extends Controller
{
    /** Categories a player can choose from, with how many live questions each has. */
    public function index(): AnonymousResourceCollection
    {
        $categories = Category::query()
            ->where('is_active', true)
            ->withCount(['questions' => fn ($q) => $q->where('status', QuestionStatus::Published->value)])
            ->orderBy('name')
            ->get();

        return CategoryResource::collection($categories);
    }
}
