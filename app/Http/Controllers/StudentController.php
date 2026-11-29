<?php

namespace App\Http\Controllers;

use App\Models\AiTutorMessage;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\DocumentProgress;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonInteraction;
use App\Models\Progress;
use App\Models\SavedItem;
use App\Models\Subject;
use App\Models\User;
use App\Models\VideoInteractionResponse;
use App\Services\GeminiTutorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class StudentController extends Controller
{
    public function dashboard(): View
    {
        return view('student.dashboard', [
            'courses' => $this->myCoursesQuery()->limit(4)->get(),
        ]);
    }

    public function courses(Request $request): View
    {
        return view('student.courses', [
            'courses' => $this->myCoursesQuery($request)->paginate(12)->withQueryString(),
            'subjects' => Subject::orderBy('name')->get(),
        ]);
    }

    public function progress(Request $request): View
    {
        return view('student.progress', [
            'courses' => $this->myCoursesQuery($request)->get(),
            'subjects' => Subject::orderBy('name')->get(),
        ]);
    }

    public function show(Course $course): View
    {
        /** @var User $user */
        $user = Auth::user();
        $isEnrolled = $course->enrollments()->where('user_id', $user->id)->where('status', 'active')->exists();

        abort_unless($isEnrolled || $course->status === 'public' || $user->hasRole(['admin', 'teacher']), 404);

        $course->load([
            'subject',
            'teacher',
            'chapters.lessons' => fn ($query) => $query->where('status', 'published'),
            'chapters.lessons.documents' => fn ($query) => $query->approved(),
            'progresses' => fn ($query) => $query->where('user_id', $user->id),
            'videoInteractions.responses' => fn ($query) => $query->where('user_id', $user->id),
        ]);

        $documents = $isEnrolled
            ? $course->documents()->approved()->with('lesson.chapter')->orderBy('title')->get()
            : collect();

        $progressByDocument = $isEnrolled && $documents->isNotEmpty()
            ? DocumentProgress::where('user_id', $user->id)->whereIn('document_id', $documents->pluck('id'))->get()->keyBy('document_id')
            : collect();

        $trackableDocs = $documents->where('allow_view', true);
        $completedTrackableCount = $trackableDocs->filter(fn ($doc) => (bool) $progressByDocument->get($doc->id)?->completed_at)->count();
        $progressPercent = $isEnrolled && $trackableDocs->count() > 0
            ? (int) round($completedTrackableCount * 100 / $trackableDocs->count())
            : 0;

        $completedLessonIds = $isEnrolled
            ? $course->progresses->where('is_completed', true)->pluck('lesson_id')->all()
            : [];

        $hasSavedTable = Schema::hasTable('saved_items');
        $savedLessonIds = $hasSavedTable
            ? SavedItem::where('user_id', $user->id)->where('course_id', $course->id)->whereNull('document_id')->pluck('lesson_id')->all()
            : [];
        $savedDocumentIds = $hasSavedTable
            ? SavedItem::where('user_id', $user->id)->where('course_id', $course->id)->whereNotNull('document_id')->pluck('document_id')->all()
            : [];

        return view('student.course-detail', [
            'course' => $course,
            'isEnrolled' => $isEnrolled,
            'documents' => $documents,
            'progressByDocument' => $progressByDocument,
            'progressPercent' => $progressPercent,
            'percentage' => $course->progressPercentageFor($user),
            'progressStatus' => $course->progressStatusFor($user),
            'lastLesson' => $course->lastStudiedLessonFor($user),
            'completedLessonIds' => $completedLessonIds,
            'savedLessonIds' => $savedLessonIds,
            'savedDocumentIds' => $savedDocumentIds,
        ]);
    }

    public function enroll(Course $course): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        abort_unless($course->status === 'public', 403, 'Khóa học này hiện chưa mở ghi danh công khai.');

        Enrollment::updateOrCreate(
            ['user_id' => $user->id, 'course_id' => $course->id],
            ['status' => 'active']
        );

        return redirect()
            ->route('student.courses.show', $course)
            ->with('status', 'Chúc mừng! Bạn đã tham gia khóa học thành công.');
    }

    public function leave(Course $course): RedirectResponse
    {
        $course->enrollments()
            ->where('user_id', Auth::id())
            ->firstOrFail()
            ->delete();

        return redirect()->route('student.courses')->with('status', 'Bạn đã rời khỏi khóa học.');
    }

    public function search(Request $request): View
    {
        $term = trim((string) $request->query('q'));
        $courses = Course::with(['subject', 'teacher'])->where('status', 'public')
            ->when($term !== '', function ($query) use ($term): void {
                $query->where(fn ($query) => $query->where('title', 'like', "%{$term}%")
                    ->orWhere('description', 'like', "%{$term}%")
                    ->orWhereRelation('subject', 'name', 'like', "%{$term}%"));
            })
            ->when($request->filled('subject_id'), fn ($query) => $query->where('subject_id', $request->input('subject_id')))
            ->latest()
            ->paginate(12)
            ->withQueryString();

        $enrolledCourseIds = Enrollment::where('user_id', Auth::id())
            ->where('status', 'active')
            ->pluck('course_id')
            ->all();

        return view('student.search', [
            'courses' => $courses,
            'term' => $term,
            'subjects' => Subject::orderBy('name')->get(),
            'enrolledCourseIds' => $enrolledCourseIds,
        ]);
    }

    public function learn(Course $course, ?Lesson $lesson = null): View|RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $isEnrolled = $course->enrollments()->where('user_id', $user->id)->where('status', 'active')->exists();

        abort_unless($isEnrolled || $user->can('update', $course), 403, 'Bạn cần tham gia khóa học này để vào học.');

        $chapters = $course->chapters()
            ->with([
                'lessons' => fn ($query) => $query->where('status', 'published'),
                'lessons.documents' => fn ($query) => $query->approved(),
                'lessons.documents.videoInteractions',
                'lessons.assignments' => fn ($query) => $query->where('status', 'published')->latest(),
            ])
            ->orderBy('position')
            ->get();

        // Flatten all lessons across chapters to find order
        $allLessons = $chapters->pluck('lessons')->flatten();

        if ($allLessons->isEmpty()) {
            return view('student.learn', [
                'course' => $course,
                'chapters' => $chapters,
                'currentLesson' => null,
                'prevLesson' => null,
                'nextLesson' => null,
                'completedLessonIds' => [],
                'currentProgress' => null,
                'percentage' => 0,
                'videoInteractions' => collect(),
                'videoResponsesByInteraction' => collect(),
                'lessonInteractions' => collect(),
                'aiMessages' => collect(),
                'aiConfigured' => filled(config('services.gemini.api_key')),
            ]);
        }

        // Determine current lesson
        if (! $lesson) {
            $lesson = $course->lastStudiedLessonFor($user) ?? $allLessons->first();
        } else {
            // Validate that lesson belongs to this course
            abort_unless($allLessons->contains('id', $lesson->id), 404);
        }

        // Find currentIndex, prev and next
        $currentIndex = $allLessons->search(fn ($item) => $item->id === $lesson->id);
        $prevLesson = $currentIndex > 0 ? $allLessons->get($currentIndex - 1) : null;
        $nextLesson = ($currentIndex !== false && $currentIndex < $allLessons->count() - 1)
            ? $allLessons->get($currentIndex + 1)
            : null;

        // Fetch user progress for all lessons in this course
        $progresses = Progress::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->get();

        $completedLessonIds = $progresses->where('is_completed', true)->pluck('lesson_id')->all();
        $currentProgress = $progresses->firstWhere('lesson_id', $lesson->id);

        // Tương tác trên video (câu hỏi theo mốc thời gian)
        $videoDoc = $lesson->documents->first(fn ($d) => $d->isVideo());
        $videoInteractions = $videoDoc
            ? $videoDoc->videoInteractions()->orderBy('timestamp_seconds')->get()
            : collect();
        $videoResponsesByInteraction = $videoInteractions->isNotEmpty()
            ? VideoInteractionResponse::where('user_id', $user->id)
                ->whereIn('video_interaction_id', $videoInteractions->pluck('id'))
                ->get()
                ->keyBy('video_interaction_id')
            : collect();

        // Tương tác / Hỏi đáp bài học
        $lessonInteractions = LessonInteraction::with([
            'user:id,name,role_id',
            'user.role:id,name,display_name',
            'replies.user:id,name,role_id',
            'replies.user.role:id,name,display_name',
            'likedByUsers:id',
        ])
            ->where('course_id', $course->id)
            ->where('lesson_id', $lesson->id)
            ->whereNull('parent_id')
            ->where('status', '!=', LessonInteraction::STATUS_HIDDEN)
            ->orderByDesc('is_pinned')
            ->latest()
            ->get();

        $aiMessages = AiTutorMessage::where('user_id', $user->id)
            ->where('lesson_id', $lesson->id)
            ->orderBy('id')
            ->limit(40)
            ->get();

        $aiConfigured = filled(config('services.gemini.api_key'));
        $aiContextReady = $aiConfigured
            ? (app(GeminiTutorService::class)->hasFreshContext($lesson)
                || Cache::has("ai_prepare_cooldown_{$lesson->id}"))
            : false;

        $isLessonSaved = Schema::hasTable('saved_items')
            ? SavedItem::where('user_id', $user->id)->where('lesson_id', $lesson->id)->whereNull('document_id')->exists()
            : false;

        return view('student.learn', [
            'course' => $course,
            'chapters' => $chapters,
            'currentLesson' => $lesson,
            'prevLesson' => $prevLesson,
            'nextLesson' => $nextLesson,
            'completedLessonIds' => $completedLessonIds,
            'currentProgress' => $currentProgress,
            'percentage' => $course->progressPercentageFor($user),
            'videoInteractions' => $videoInteractions,
            'videoResponsesByInteraction' => $videoResponsesByInteraction,
            'lessonInteractions' => $lessonInteractions,
            'aiMessages' => $aiMessages,
            'aiConfigured' => $aiConfigured,
            'aiContextReady' => $aiContextReady,
            'isLessonSaved' => $isLessonSaved,
        ]);
    }

    public function toggleLessonProgress(Request $request, Course $course, Lesson $lesson): JsonResponse|RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $isEnrolled = $course->enrollments()->where('user_id', $user->id)->where('status', 'active')->exists();

        abort_unless($isEnrolled || $user->can('update', $course), 403);
        abort_unless($lesson->chapter && $lesson->chapter->course_id === $course->id, 404);

        $progress = Progress::firstOrNew([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
        ]);

        $progress->is_completed = ! $progress->is_completed;
        $progress->completed_at = $progress->is_completed ? now() : null;
        $progress->save();

        $percentage = $course->progressPercentageFor($user);
        $status = $course->progressStatusFor($user);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'is_completed' => $progress->is_completed,
                'percentage' => $percentage,
                'status' => $status,
                'status_label' => $course->progressStatusLabel($user),
            ]);
        }

        $message = $progress->is_completed ? 'Đã đánh dấu hoàn thành bài học.' : 'Đã bỏ đánh dấu hoàn thành bài học.';

        return redirect()->back()->with('status', $message);
    }

    public function updateVideoPosition(Request $request, Course $course, Lesson $lesson): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $isEnrolled = $course->enrollments()->where('user_id', $user->id)->where('status', 'active')->exists();

        abort_unless($isEnrolled || $user->can('update', $course), 403);
        abort_unless($lesson->chapter && $lesson->chapter->course_id === $course->id, 404);

        $seconds = max(0, min(86400, (int) $request->input('seconds', 0)));
        $duration = max(0, min(86400, (int) $request->input('duration', 0)));
        $isEnded = filter_var($request->input('is_ended', false), FILTER_VALIDATE_BOOLEAN);

        $progress = Progress::firstOrNew([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
        ]);

        // Tiến độ video luôn lấy thời lượng xem lớn nhất, không bị tụt khi tua lùi ôn lại bài
        $progress->last_position_seconds = max((int) $progress->last_position_seconds, $seconds);
        if ($duration > 0) {
            $progress->duration_seconds = max((int) $progress->duration_seconds, $duration);
        }

        // Chỉ hoàn thành bài học khi xem hết video (khi video kết thúc hoặc xem đến cuối thời lượng)
        if ($isEnded || ($progress->duration_seconds > 0 && $progress->last_position_seconds >= ($progress->duration_seconds - 2))) {
            $progress->is_completed = true;
            $progress->completed_at = $progress->completed_at ?: now();
        }

        $progress->save();

        return response()->json([
            'success' => true,
            'last_position_seconds' => $progress->last_position_seconds,
            'duration_seconds' => $progress->duration_seconds,
            'watched_percentage' => $progress->watchedPercentage(),
            'is_completed' => (bool) $progress->is_completed,
            'percentage' => $course->progressPercentageFor($user),
            'status' => $course->progressStatusFor($user),
            'status_label' => $course->progressStatusLabel($user),
        ]);
    }

    private function myCoursesQuery(?Request $request = null)
    {
        /** @var User $user */
        $user = Auth::user();
        $userId = $user->id;

        return Course::with([
            'subject',
            'teacher',
            'enrollments' => fn ($query) => $query->where('user_id', $userId),
            'chapters.lessons' => fn ($query) => $query->where('status', 'published'),
            'chapters.lessons.documents:id,lesson_id,type,mime_type,original_name,status,approval_status',
            'progresses' => fn ($query) => $query->where('user_id', $userId),
            'videoInteractions.responses' => fn ($query) => $query->where('user_id', $userId),
        ])
            ->whereHas('enrollments', fn ($query) => $query->where('user_id', $userId))
            ->withProgressFor($user)
            ->when($request?->filled('q'), function ($query) use ($request): void {
                $term = trim((string) $request->input('q'));
                $query->where(function ($query) use ($term): void {
                    $query->where('title', 'like', "%{$term}%")
                        ->orWhere('description', 'like', "%{$term}%")
                        ->orWhereRelation('subject', 'name', 'like', "%{$term}%");
                });
            })
            ->when($request?->filled('subject_id'), fn ($query) => $query->where('subject_id', $request->input('subject_id')))
            ->latest();
    }

    // ─── Bài tập: Danh sách bài tập của khóa học ───────────────────────

    public function assignments(Course $course): View
    {
        /** @var User $user */
        $user = Auth::user();
        $this->checkEnrolled($course, $user);

        $assignments = $course->assignments()
            ->where('status', 'published')
            ->with('lesson')
            ->get()
            ->map(function (Assignment $a) use ($user) {
                $a->my_submission = $a->submissions()->where('user_id', $user->id)->first();

                return $a;
            });

        return view('student.assignments', compact('course', 'assignments'));
    }

    // ─── Bài tập: Trang làm bài ────────────────────────────────────────

    public function doAssignment(Course $course, Assignment $assignment): View|RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $this->checkEnrolled($course, $user);

        abort_if($assignment->course_id !== $course->id, 404);
        abort_if(! $assignment->isPublished(), 403, 'Bài tập chưa được mở.');

        // Nếu đã nộp → redirect về kết quả
        $existing = $assignment->submissions()->where('user_id', $user->id)->first();
        if ($existing) {
            return redirect()->route('student.assignments.result', [$course, $assignment]);
        }

        return view('student.do-assignment', compact('course', 'assignment'));
    }

    // ─── Helper: Kiểm tra học viên đã ghi danh chưa ────────────────────

    private function checkEnrolled(Course $course, User $user): void
    {
        $enrolled = $course->enrollments()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->exists();
        abort_unless($enrolled, 403, 'Bạn chưa ghi danh khóa học này.');
    }
}
