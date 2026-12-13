<?php

namespace App\Http\Controllers;

use App\Http\Requests\CategoryRequest;
use App\Models\Category;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Category management by the admins of the organization. The page is Admin\CategoryController (#41).
 */
class CategoryController extends Controller
{
    public function store(CategoryRequest $request): RedirectResponse
    {
        Category::create($request->validated());

        return back()->with('toast', 'Catégorie créée.');
    }

    public function update(CategoryRequest $request, Category $category): RedirectResponse
    {
        $category->update($request->validated());

        return back()->with('toast', 'Catégorie modifiée.');
    }

    public function destroy(Category $category): RedirectResponse
    {
        Gate::authorize('delete', $category);

        // courses.category_id is "nullOnDelete": the courses stay, without a category.
        $category->delete();

        return back()->with('toast', 'Catégorie supprimée.');
    }
}
