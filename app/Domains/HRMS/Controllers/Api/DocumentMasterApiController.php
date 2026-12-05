<?php

namespace App\Domains\HRMS\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Domains\HRMS\Models\DocumentCategory;
use App\Domains\HRMS\Models\DocumentMaster;
use App\Domains\HRMS\Repositories\DocumentMasterRepositoryInterface;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

class DocumentMasterApiController extends Controller
{
    public function __construct(
        private readonly DocumentMasterRepositoryInterface $documentMasterRepository
    ) {}

    /**
     * Helper for standardized success JSON response.
     */
    private function sendSuccess(mixed $data = null, string $message = 'Operation successful', int $statusCode = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $statusCode);
    }

    /**
     * Helper for standardized error JSON response.
     */
    private function sendError(string $message = 'An error occurred', int $statusCode = 400, mixed $errors = null): JsonResponse
    {
        $response = [
            'success' => false,
            'message' => $message,
        ];
        if ($errors !== null) {
            $response['errors'] = $errors;
        }
        return response()->json($response, $statusCode);
    }

    /**
     * Helper to check if current user is HR Admin / Document Manager.
     */
    private function isHrAdmin(): bool
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }

        return (bool) (
            $user->hasHrPermission('hr.settings.manage') ||
            $user->hasHrPermission('hrms.documents.manage')
        );
    }

    /**
     * Null-safe authorization check.
     */
    private function authorizeUser(): ?JsonResponse
    {
        if (!auth()->check()) {
            $authUser = request()->getUser();
            $authPass = request()->getPassword();
            if ($authUser && $authPass) {
                if (!auth()->attempt(['email' => $authUser, 'password' => $authPass])) {
                    return $this->sendError('Invalid HTTP Basic Auth credentials.', 401);
                }
            } else {
                return $this->sendError('Unauthenticated access. Please provide valid credentials.', 401);
            }
        }
        return null;
    }

    /**
     * GET /api/hrms/documents-master
     * Display the document master dashboard with categories and documents tabs.
     */
    public function index(Request $request): JsonResponse
    {
        if ($authError = $this->authorizeUser()) {
            return $authError;
        }

        $data = $this->documentMasterRepository->getIndexData($request->all());

        return $this->sendSuccess($data, 'Document masters dashboard data loaded successfully.');
    }

    /**
     * POST /api/hrms/documents-master/categories
     * Store a new document category.
     */
    public function storeCategory(Request $request): JsonResponse
    {
        if ($authError = $this->authorizeUser()) {
            return $authError;
        }

        if (!$this->isHrAdmin()) {
            return $this->sendError('Unauthorized action. Only HR Admins can manage document categories.', 403);
        }

        $validated = $request->validate([
            'company_id'  => 'required|exists:companies,id',
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
        ]);

        $category = $this->documentMasterRepository->storeCategory($validated);

        return $this->sendSuccess($category, 'Document category created successfully.', 201);
    }

    /**
     * PUT /api/hrms/documents-master/categories/{id}
     * Update an existing document category.
     */
    public function updateCategory(Request $request, mixed $id): JsonResponse
    {
        if ($authError = $this->authorizeUser()) {
            return $authError;
        }

        if (!$this->isHrAdmin()) {
            return $this->sendError('Unauthorized action. Only HR Admins can manage document categories.', 403);
        }

        $category = DocumentCategory::find($id);
        if (!$category) {
            return $this->sendError("Document category with ID '{$id}' not found.", 404);
        }

        $validated = $request->validate([
            'company_id'  => 'required|exists:companies,id',
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
        ]);

        $this->documentMasterRepository->updateCategory($category, $validated);

        return $this->sendSuccess($category->fresh(), 'Document category updated successfully.');
    }

    /**
     * DELETE /api/hrms/documents-master/categories/{id}
     * Delete an existing document category.
     */
    public function destroyCategory(mixed $id): JsonResponse
    {
        if ($authError = $this->authorizeUser()) {
            return $authError;
        }

        if (!$this->isHrAdmin()) {
            return $this->sendError('Unauthorized action. Only HR Admins can manage document categories.', 403);
        }

        $category = DocumentCategory::find($id);
        if (!$category) {
            return $this->sendError("Document category with ID '{$id}' not found.", 404);
        }

        if ($category->documentMasters()->exists()) {
            return $this->sendError('Cannot delete category because it has associated document masters.', 422);
        }

        $this->documentMasterRepository->deleteCategory($category);

        return $this->sendSuccess(['id' => (int)$id], 'Document category deleted successfully.');
    }

    /**
     * POST /api/hrms/documents-master/documents
     * Store a new document master.
     */
    public function storeDocument(Request $request): JsonResponse
    {
        if ($authError = $this->authorizeUser()) {
            return $authError;
        }

        if (!$this->isHrAdmin()) {
            return $this->sendError('Unauthorized action. Only HR Admins can manage document masters.', 403);
        }

        $tenantId = tenant_id() ?? auth()->user()?->tenant_id;

        $validated = $request->validate([
            'document_category_id'  => 'required|exists:document_categories,id',
            'name'                  => 'required|string|max:255',
            'code'                  => [
                'required',
                'string',
                'max:50',
                Rule::unique('document_masters', 'code')->where(fn($q) => $tenantId ? $q->where('tenant_id', $tenantId) : $q->whereNull('tenant_id')),
            ],
            'description'           => 'nullable|string|max:1000',
            'is_required'           => 'nullable|boolean',
            'upload_responsibility' => 'required|string|in:employee,hr,both',
            'approval_required'     => 'nullable|boolean',
            'requires_signature'    => 'nullable|boolean',
            'expiry_applicable'     => 'nullable|boolean',
            'reminder_days_before'  => 'nullable|required_if:expiry_applicable,1,true,on|integer|min:1',
            'employee_can_view'     => 'nullable|boolean',
            'employee_can_download' => 'nullable|boolean',
            'status'                => 'required|string|in:active,inactive',
        ]);

        $validated['is_required'] = $request->boolean('is_required');
        $validated['approval_required'] = $request->boolean('approval_required');
        $validated['requires_signature'] = $request->boolean('requires_signature');
        $validated['expiry_applicable'] = $request->boolean('expiry_applicable');
        if ($validated['upload_responsibility'] !== 'hr') {
            $validated['employee_can_view'] = true;
            $validated['employee_can_download'] = true;
        } else {
            $validated['employee_can_view'] = $request->boolean('employee_can_view');
            $validated['employee_can_download'] = $request->has('employee_can_download')
                ? $request->boolean('employee_can_download')
                : $validated['employee_can_view'];
        }

        if (empty($validated['expiry_applicable'])) {
            $validated['reminder_days_before'] = null;
        }

        $document = $this->documentMasterRepository->storeDocument($validated);

        return $this->sendSuccess($document, 'Document master created successfully.', 201);
    }

    /**
     * PUT /api/hrms/documents-master/documents/{id}
     * Update an existing document master.
     */
    public function updateDocument(Request $request, mixed $id): JsonResponse
    {
        if ($authError = $this->authorizeUser()) {
            return $authError;
        }

        if (!$this->isHrAdmin()) {
            return $this->sendError('Unauthorized action. Only HR Admins can manage document masters.', 403);
        }

        $document = DocumentMaster::find($id);
        if (!$document) {
            return $this->sendError("Document master with ID '{$id}' not found.", 404);
        }

        $tenantId = $document->tenant_id ?? tenant_id() ?? auth()->user()?->tenant_id;

        $validated = $request->validate([
            'document_category_id'  => 'required|exists:document_categories,id',
            'name'                  => 'required|string|max:255',
            'code'                  => [
                'required',
                'string',
                'max:50',
                Rule::unique('document_masters', 'code')->where(fn($q) => $tenantId ? $q->where('tenant_id', $tenantId) : $q->whereNull('tenant_id'))->ignore($document->id),
            ],
            'description'           => 'nullable|string|max:1000',
            'is_required'           => 'nullable|boolean',
            'upload_responsibility' => 'required|string|in:employee,hr,both',
            'approval_required'     => 'nullable|boolean',
            'requires_signature'    => 'nullable|boolean',
            'expiry_applicable'     => 'nullable|boolean',
            'reminder_days_before'  => 'nullable|required_if:expiry_applicable,1,true,on|integer|min:1',
            'employee_can_view'     => 'nullable|boolean',
            'employee_can_download' => 'nullable|boolean',
            'status'                => 'required|string|in:active,inactive',
        ]);

        $validated['is_required'] = $request->boolean('is_required');
        $validated['approval_required'] = $request->boolean('approval_required');
        $validated['requires_signature'] = $request->boolean('requires_signature');
        $validated['expiry_applicable'] = $request->boolean('expiry_applicable');
        if ($validated['upload_responsibility'] !== 'hr') {
            $validated['employee_can_view'] = true;
            $validated['employee_can_download'] = true;
        } else {
            $validated['employee_can_view'] = $request->boolean('employee_can_view');
            $validated['employee_can_download'] = $request->has('employee_can_download')
                ? $request->boolean('employee_can_download')
                : $validated['employee_can_view'];
        }

        if (empty($validated['expiry_applicable'])) {
            $validated['reminder_days_before'] = null;
        }

        $this->documentMasterRepository->updateDocument($document, $validated);

        return $this->sendSuccess($document->fresh(), 'Document master updated successfully.');
    }

    /**
     * DELETE /api/hrms/documents-master/documents/{id}
     * Delete an existing document master.
     */
    public function destroyDocument(mixed $id): JsonResponse
    {
        if ($authError = $this->authorizeUser()) {
            return $authError;
        }

        if (!$this->isHrAdmin()) {
            return $this->sendError('Unauthorized action. Only HR Admins can manage document masters.', 403);
        }

        $document = DocumentMaster::find($id);
        if (!$document) {
            return $this->sendError("Document master with ID '{$id}' not found.", 404);
        }

        $this->documentMasterRepository->deleteDocument($document);

        return $this->sendSuccess(['id' => (int)$id], 'Document master deleted successfully.');
    }

    /**
     * PATCH /api/hrms/documents-master/documents/{id}/toggle
     * Toggle the status (active/inactive) of an existing document master.
     */
    public function toggleStatus(mixed $id): JsonResponse
    {
        if ($authError = $this->authorizeUser()) {
            return $authError;
        }

        if (!$this->isHrAdmin()) {
            return $this->sendError('Unauthorized action. Only HR Admins can manage document masters.', 403);
        }

        $document = DocumentMaster::find($id);
        if (!$document) {
            return $this->sendError("Document master with ID '{$id}' not found.", 404);
        }

        $newStatus = $document->status === 'active' ? 'inactive' : 'active';
        
        $this->documentMasterRepository->updateDocument($document, [
            'status' => $newStatus
        ]);

        return $this->sendSuccess($document->fresh(), 'Document status toggled successfully.');
    }

    /**
     * Parse and extract HTML content from uploaded Word/HTML template file (.docx, .html, .txt).
     */
    public function parseTemplateFile(Request $request): JsonResponse
    {
        if ($authError = $this->authorizeUser()) {
            return $authError;
        }

        if (!$this->isHrAdmin()) {
            return $this->sendError('Unauthorized action. Only HR Admins can manage document templates.', 403);
        }

        $request->validate([
            'template_file' => 'required|file|mimes:html,htm,txt,docx|max:10240',
        ]);

        $templateService = app(\App\Domains\HRMS\Services\DocumentTemplateService::class);
        $extractedContent = $templateService->importTemplateFromFile($request->file('template_file'));

        return $this->sendSuccess([
            'body_content' => $extractedContent,
            'file_name'    => $request->file('template_file')->getClientOriginalName(),
        ], 'Template file parsed successfully');
    }
}
