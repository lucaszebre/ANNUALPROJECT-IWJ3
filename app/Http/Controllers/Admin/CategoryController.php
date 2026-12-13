<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\View\View;

/**
 * Admin panel (#41): the categories page. The forms post to App\Http\Controllers\CategoryController.
 */
class CategoryController extends Controller
{
    public function __invoke(): View
    {
        return view('admin.categories', [
            'categories' => Category::query()->withCount('courses')->orderBy('name')->get(),
        ]);
    }
}
