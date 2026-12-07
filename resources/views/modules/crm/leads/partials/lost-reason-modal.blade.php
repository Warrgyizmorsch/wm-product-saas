{{-- Asks why a lead is lost before the status change is sent (PDF 4.1: record the loss reason). Shared by the lead list and the lead sheet.
     Open it with openLeadLostModal(actionUrl, onCancel): actionUrl = the lead's status route, onCancel = called when the user backs out. --}}
<x-ui.modal id="leadLostModal" title="Mark lead as Lost" :centered="true" :showFooter="false">
    <form method="POST" action="#" id="leadLostForm">
        @csrf
        @method('PATCH')
        <input type="hidden" name="status" value="Lost">

        <div class="mb-3">
            <label for="leadLostReason" class="form-label fw-semibold fs-12 text-dark">Loss reason <span class="text-danger">*</span></label>
            <select name="lost_reason" id="leadLostReason" class="form-select fs-13" required>
                <option value="">Select a reason</option>
                @foreach (\App\Domains\CRM\Models\Lead::LOST_REASONS as $lostReasonOption)
                    <option value="{{ $lostReasonOption }}">{{ $lostReasonOption }}</option>
                @endforeach
            </select>
        </div>

        <div class="mb-1">
            <label for="leadLostNotes" class="form-label fw-semibold fs-12 text-dark">Notes <span id="leadLostNotesRequired" class="text-danger d-none">*</span></label>
            <textarea name="lost_notes" id="leadLostNotes" class="form-control fs-13" rows="3" maxlength="1000"
                placeholder="Competitor name, the price they quoted, anything worth remembering"></textarea>
        </div>

        <div class="d-flex justify-content-end gap-2 border-top pt-3 mt-3">
            <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-sm btn-danger px-4">Mark as Lost</button>
        </div>
    </form>
</x-ui.modal>

<script>
    (function () {
        let submitted = false;
        let cancelCallback = null;

        window.openLeadLostModal = function (actionUrl, onCancel) {
            submitted = false;
            cancelCallback = typeof onCancel === 'function' ? onCancel : null;
            document.getElementById('leadLostForm').setAttribute('action', actionUrl);
            document.getElementById('leadLostReason').value = '';
            document.getElementById('leadLostNotes').value = '';
            document.getElementById('leadLostNotesRequired').classList.add('d-none');
            $('#leadLostModal').modal('show');
        };

        document.addEventListener('DOMContentLoaded', function () {
            const form = document.getElementById('leadLostForm');
            const reason = document.getElementById('leadLostReason');
            const notes = document.getElementById('leadLostNotes');
            const star = document.getElementById('leadLostNotesRequired');

            // "Other" needs a note, any other reason does not.
            reason.addEventListener('change', function () {
                const needsNote = reason.value === 'Other';
                notes.required = needsNote;
                star.classList.toggle('d-none', !needsNote);
            });

            form.addEventListener('submit', function () { submitted = true; });

            $('#leadLostModal').on('hidden.bs.modal', function () {
                if (!submitted && cancelCallback) cancelCallback();
                cancelCallback = null;
            });
        });
    })();
</script>
