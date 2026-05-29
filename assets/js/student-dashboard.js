/**
 * Student dashboard: beneficiary form, notifications, status.
 */

(function () {
  const alertBox = document.getElementById('alert-box');
  const loading = document.getElementById('loading');

  function showPageLoading(on) {
    loading.classList.toggle('show', on);
  }

  async function init() {
    showPageLoading(true);
    const user = await requireAuth('student');
    if (!user) return;

    document.getElementById('welcome-name').textContent = user.fullname;
    document.getElementById('user-greeting').textContent = user.fullname;

    await Promise.all([loadBeneficiary(), loadNotifications()]);
    showPageLoading(false);

    setInterval(() => {
      loadBeneficiary();
      loadNotifications();
    }, 60000);
  }

  async function loadBeneficiary() {
    try {
      const res = await API.get('/beneficiary');
      const b = res.data.beneficiary;
      const statusEl = document.getElementById('insurance-status');
      if (b) {
        document.getElementById('ben-fullname').value = b.fullname || '';
        document.getElementById('ben-relationship').value = b.relationship || '';
        document.getElementById('ben-contact').value = b.contact_number || '';
        document.getElementById('ben-address').value = b.address || '';
        statusEl.textContent = b.status || 'Not Updated';
        statusEl.style.color = b.status === 'Updated' ? '#2e7d32' : 'var(--evsu-dark-red)';
        document.getElementById('last-updated').textContent = b.updated_at
          ? new Date(b.updated_at).toLocaleString() : '—';
      } else {
        statusEl.textContent = 'Not Updated';
        statusEl.style.color = 'var(--evsu-dark-red)';
        document.getElementById('last-updated').textContent = '—';
      }
    } catch (err) {
      showAlert(alertBox, err.message, 'danger');
    }
  }

  async function loadNotifications() {
    try {
      const res = await API.get('/notifications');
      const list = res.data.notifications || [];
      const el = document.getElementById('notification-list');
      document.getElementById('notify-count').textContent = list.length;
      const badge = document.getElementById('notify-badge');
      if (list.length > 0) {
        badge.textContent = list.length;
        badge.classList.remove('hidden');
      } else {
        badge.classList.add('hidden');
      }
      if (!list.length) {
        el.innerHTML = '<li class="muted">No notifications yet.</li>';
        return;
      }
      el.innerHTML = list.map(n => `
        <li>
          <strong>${escapeHtml(n.title)}</strong>
          <span class="status-badge ${n.delivery_status === 'sent' ? 'updated' : 'not-updated'}" style="float:right">${escapeHtml(n.delivery_status)}</span>
          <p class="muted" style="margin:6px 0 0">${escapeHtml(n.message)}</p>
          <small class="muted">${new Date(n.created_at).toLocaleString()}</small>
        </li>
      `).join('');
    } catch (_) { /* ignore */ }
  }

  document.getElementById('beneficiary-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('save-ben-btn');
    setLoading(btn, true);
    try {
      const res = await API.post('/beneficiary', {
        fullname: document.getElementById('ben-fullname').value.trim(),
        relationship: document.getElementById('ben-relationship').value.trim(),
        contact_number: document.getElementById('ben-contact').value.trim(),
        address: document.getElementById('ben-address').value.trim(),
      });
      showAlert(alertBox, res.message || 'Saved successfully.', 'success');
      await loadBeneficiary();
    } catch (err) {
      showAlert(alertBox, err.message, 'danger');
    } finally {
      setLoading(btn, false);
    }
  });

  function escapeHtml(s) {
    const d = document.createElement('div');
    d.textContent = s;
    return d.innerHTML;
  }

  init();
})();
