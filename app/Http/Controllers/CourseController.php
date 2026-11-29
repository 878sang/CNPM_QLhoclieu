<?php

namespace App\Http\Controllers;

use App\Http\Requests\CourseRequest;
use App\Models\Course;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class CourseController extends Controller
{
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $courses = Course::with(['subject', 'teacher'])
            ->withCount(['enrollments', 'chapters', 'documents'])
            ->unless($user->hasRole('admin'), fn ($query) => $query->where('teacher_id', $user->id))
            ->when($request->filled('q'), function ($query) use ($request): void {
                $term = trim((string) $request->input('q'));
                $query->where(function ($query) use ($term): void {
                    $query->where('title', 'like', "%{$term}%")
                        ->orWhere('description', 'like', "%{$term}%")
                        ->orWhereRelation('subject', 'name', 'like', "%{$term}%");
                });
            })
            ->when($request->filled('subject_id'), fn ($query) => $query->where('subject_id', $request->input('subject_id')))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->input('status')))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('courses.index', [
            'courses' => $courses,
            'subjects' => Subject::orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Course::class);

        return view('courses.form', $this->formData(new Course(['status' => 'draft'])));
    }

    public function store(CourseRequest $request): RedirectResponse
    {
        $data = $request->safe()->except('cover_image');
        $data['teacher_id'] ??= $request->user()->id;

        if ($request->hasFile('cover_image')) {
            $data['cover_image'] = $request->file('cover_image')->store('courses', 'public');
        }

        Course::create($data);

        return redirect()->route('courses.index')->with('status', 'Khóa học đã được tạo.');
    }

    public function edit(Course $course): View
    {
        $this->authorize('update', $course);

        return view('courses.form', $this->formData($course));
    }

    public function show(Request $request, Course $course): View
    {
        $this->authorize('view', $course);

        $activeTab = $request->query('tab', 'content');

        $relations = ['subject', 'teacher'];
        $course->loadCount(['enrollments', 'documents', 'assignments']);

        if ($activeTab === 'progress') {
            $relations = [
                ...$relations,
                'chapters.lessons.documents.videoInteractions.responses',
                'videoInteractions.responses',
                'enrollments.user',
                'progresses',
            ];
        } elseif ($activeTab === 'students') {
            $relations = [
                ...$relations,
                'chapters.lessons:id,chapter_id,title,position,status',
                'enrollments.user',
            ];
        } elseif ($activeTab === 'documents') {
            $relations = [
                ...$relations,
                'chapters.lessons:id,chapter_id,title,position,status',
                'documents.lesson.chapter',
            ];
        } else {
            // tab 'content' hoặc 'info': chỉ tải những quan hệ thực sự dùng
            $relations = [
                ...$relations,
                'chapters.lessons.documents.videoInteractions',
            ];
        }

        return view('courses.show', [
            'course' => $course->load($relations),
        ]);
    }

    public function update(CourseRequest $request, Course $course): RedirectResponse
    {
        $data = $request->safe()->except('cover_image');
        $previousCover = $course->cover_image;

        if ($request->hasFile('cover_image')) {
            $data['cover_image'] = $request->file('cover_image')->store('courses', 'public');
        }

        $course->update($data);

        if (isset($data['cover_image']) && $previousCover) {
            Storage::disk('public')->delete($previousCover);
        }

        return redirect()->route('courses.index')->with('status', 'Khóa học đã được cập nhật.');
    }

    public function destroy(Course $course): RedirectResponse
    {
        $this->authorize('delete', $course);

        if ($course->cover_image) {
            Storage::disk('public')->delete($course->cover_image);
        }

        $course->delete();

        return redirect()->route('courses.index')->with('status', 'Khóa học đã được xóa.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(Course $course): array
    {
        /** @var User $user */
        $user = Auth::user();

        return [
            'course' => $course,
            'layout' => $user->hasRole('admin') ? 'layouts.admin' : 'layouts.teacher',
            'coverImageUrl' => $course->cover_image
                ? Storage::disk('public')->url($course->cover_image)
                : null,
            'subjects' => Subject::orderBy('name')->get(),
            'teachers' => $user->hasRole('admin')
                ? User::whereRelation('role', 'name', 'teacher')->orderBy('name')->get()
                : collect(),
        ];
    }
}
