// Bulk actions for the attendance register. Each row carries the register
// status implied by that member's poll answer in data-poll-status.

function registerRows() {
    const table = document.getElementById('attendance-register');

    return table == null ? [] : Array.from(table.querySelectorAll('tbody tr[data-poll-status]'));
}

function setRegisterRowStatus(row, value) {
    const radio = row.querySelector('.register-status[value="' + value + '"]');

    if (radio != null) {
        radio.checked = true;
        radio.dispatchEvent(new Event('change', { bubbles: true }));
    }
}

function setWholeRegister(value) {
    registerRows().forEach((row) => setRegisterRowStatus(row, value));
}

// Marks everyone the poll accounts for; anyone it doesn't is left alone
// so that a genuine "we don't know" stays visible. A dep's name goes in an
// empty note, or after the existing note when the table has data-append-poll-notes.
function fillRegisterFromPoll() {
    const append = document.getElementById('attendance-register')?.hasAttribute('data-append-poll-notes');

    registerRows().forEach((row) => {
        const value = Number(row.getAttribute('data-poll-status'));
        const note = row.getAttribute('data-poll-note');
        const noteInput = row.querySelector('input[name^="notes["]');

        if (value > 0) {
            setRegisterRowStatus(row, value);
        }

        if (note == null || noteInput == null) {
            return;
        }

        const existing = noteInput.value.trim();
        const filled = existing === '' ? note : (append && !existing.includes(note) ? existing + '; ' + note : null);

        if (filled != null && (noteInput.maxLength < 0 || filled.length <= noteInput.maxLength)) {
            noteInput.value = filled;
            noteInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
}

document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-register-fill], [data-register-set]');

    if (button == null) {
        return;
    }

    if (button.hasAttribute('data-register-fill')) {
        fillRegisterFromPoll();
    } else {
        setWholeRegister(button.dataset.registerSet);
    }
});
