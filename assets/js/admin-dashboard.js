/**
 * Administrator dashboard: stats, student table, logs, notifications.
 */

(function () {
  let currentPage = 1;
  const limit = 10;
  const editModal = document.getElementById('editModal');

  document.querySelectorAll('.sidebar .nav-item[data-panel]').forEach(link => {
    link.addEventListener('click', (e) => {
      e.preventDefault();
      document.querySelectorAll('.sidebar .nav-item').forEach(l => l.classList.remove('active'));
      link.classList.add('active');
      const panel = link.dataset.panel;
      document.querySelectorAll('[id^="panel-"]').forEach(p => p.classList.add('hidden'));
      document.getElementById('panel-' + panel).classList.remove('hidden');
      if (panel === 'students') loadStudents();
      if (panel === 'notifications') loadAdminNotifications();
      if (panel === 'failed') loadFailed();
      if (panel === 'login-history') loadLoginHistory();
      if (panel === 'activity') loadActivity();
    });
  });

  document.getElementById('btn-search').addEventListener('click', () => {
    currentPage = 1;
    loadStudents();
  });

  document.getElementById('save-edit-btn').addEventListener('click', saveEdit);
  document.getElementById('modal-close').addEventListener('click', closeModal);
  document.getElementById('modal-cancel').addEventListener('click', closeModal);
  editModal.addEventListener('click', (e) => {
    if (e.target === editModal) closeModal();
  });

  function openModal() { editModal.classList.add('show'); }
  function closeModal() { editModal.classList.remove('show'); }

  async function init() {
    showLoading(true);
    const user = await requireAuth('admin');
    if (!user) return;
    document.getElementById('admin-name').textContent = user.fullname;
    await loadStats();
    showLoading(false);
    setInterval(loadStats, 30000);
  }

  function showLoading(on) {
    document.getElementById('loading').classList.toggle('show', !!on);
  }

  async function loadStats() {
    try {
      const res = await API.get('/admin/stats');
      const d = res.data;
      document.getElementById('stat-total').textContent = d.total_students;
      document.getElementById('stat-updated').textContent = d.updated_records;
      document.getElementById('stat-not-updated').textContent = d.not_updated_records;
    } catch (err) {
      showAlert(document.getElementById('alert-box'), err.message, 'danger');
    }
  }

  async function loadStudents() {
    const search = document.getElementById('search-students').value.trim();
    const status = document.getElementById('filter-status').value;
    let q = `/admin/students?page=${currentPage}&limit=${limit}`;
    if (search) q += '&search=' + encodeURIComponent(search);
    if (status) q += '&status=' + encodeURIComponent(status);

    try {
      const res = await API.get(q);
      const tbody = document.getElementById('students-tbody');
      const rows = res.data.students || [];
      if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:var(--evsu-gray)">No records found.</td></tr>';
        return;
      }
      tbody.innerHTML = rows.map(row => {
        const ben = row.beneficiaries?.[0] || {};
        const st = ben.status || 'Not Updated';
        const cls = st === 'Updated' ? 'updated' : 'not-updated';
        return `<tr>
          <td>${esc(row.student_id)}</td>
          <td>${esc(row.fullname)}</td>
          <td>${esc(row.email)}</td>
          <td><span class="status-badge ${cls}">${esc(st)}</span></td>
          <td>${ben.updated_at ? new Date(ben.updated_at).toLocaleDateString() : '—'}</td>
          <td><button type="button" class="btn btn-primary btn-edit" style="padding:8px 16px;font-size:13px"
            data-user-id="${esc(row.id)}"
            data-fullname="${esc(ben.fullname || '')}"
            data-relationship="${esc(ben.relationship || '')}"
            data-contact="${esc(ben.contact_number || '')}"
            data-address="${esc(ben.address || '')}">Edit</button></td>
        </tr>`;
      }).join('');

      tbody.querySelectorAll('.btn-edit').forEach(btn => {
        btn.addEventListener('click', () => openEdit(btn.dataset.userId, {
          fullname: btn.dataset.fullname,
          relationship: btn.dataset.relationship,
          contact_number: btn.dataset.contact,
          address: btn.dataset.address,
        }));
      });
      renderPagination(res.data.page);
    } catch (err) {
      showAlert(document.getElementById('alert-box'), err.message, 'danger');
    }
  }

  window.openEdit = function (userId, ben) {
    document.getElementById('edit-user-id').value = userId;
    document.getElementById('edit-fullname').value = ben.fullname || '';
    document.getElementById('edit-relationship').value = ben.relationship || '';
    document.getElementById('edit-contact').value = ben.contact_number || '';
    document.getElementById('edit-address').value = ben.address || '';
    openModal();
  };

  async function saveEdit() {
    const userId = document.getElementById('edit-user-id').value;
    try {
      await API.post('/beneficiary', {
        user_id: userId,
        fullname: document.getElementById('edit-fullname').value.trim(),
        relationship: document.getElementById('edit-relationship').value.trim(),
        contact_number: document.getElementById('edit-contact').value.trim(),
        address: document.getElementById('edit-address').value.trim(),
      });
      closeModal();
      showAlert(document.getElementById('alert-box'), 'Record updated.', 'success');
      loadStudents();
      loadStats();
    } catch (err) {
      showAlert(document.getElementById('alert-box'), err.message, 'danger');
    }
  }

  async function loadAdminNotifications() {
    const res = await API.get('/admin/notifications');
    const tbody = document.getElementById('notifications-tbody');
    const rows = res.data.notifications || [];
    tbody.innerHTML = rows.map(n => `<tr>
      <td>${esc(n.users?.fullname || n.user_id)}</td>
      <td>${esc(n.title)}</td>
      <td>${esc(n.delivery_status)}</td>
      <td>${new Date(n.created_at).toLocaleString()}</td>
    </tr>`).join('') || '<tr><td colspan="4">No data</td></tr>';
  }

  async function loadFailed() {
    const res = await API.get('/admin/failed-notifications');
    const tbody = document.getElementById('failed-tbody');
    const rows = res.data.failed || [];
    tbody.innerHTML = rows.map(f => `<tr>
      <td>${esc(f.recipient_email)}</td>
      <td>${esc(f.error_reason)}</td>
      <td>${new Date(f.created_at).toLocaleString()}</td>
      <td><button type="button" class="btn btn-primary btn-retry" style="padding:6px 12px;font-size:12px" data-id="${esc(f.id)}">Retry</button></td>
    </tr>`).join('') || '<tr><td colspan="4">No failed notifications</td></tr>';

    tbody.querySelectorAll('.btn-retry').forEach(btn => {
      btn.addEventListener('click', () => retryFailed(btn.dataset.id));
    });
  }

  async function retryFailed(id) {
    try {
      await API.post('/admin/retry-notification', { id });
      showAlert(document.getElementById('alert-box'), 'Retry sent.', 'success');
      loadFailed();
    } catch (err) {
      showAlert(document.getElementById('alert-box'), err.message, 'danger');
    }
  }

  async function loadLoginHistory() {
    const res = await API.get('/admin/login-history');
    const tbody = document.getElementById('login-tbody');
    const rows = res.data.history || [];
    tbody.innerHTML = rows.map(h => `<tr>
      <td>${esc(h.email)}</td>
      <td>${esc(h.login_status)}</td>
      <td>${esc(h.role)}</td>
      <td>${esc(h.ip_address)}</td>
      <td>${new Date(h.created_at).toLocaleString()}</td>
    </tr>`).join('') || '<tr><td colspan="5">No history</td></tr>';
  }

  async function loadActivity() {
    const res = await API.get('/admin/activity-logs');
    const tbody = document.getElementById('activity-tbody');
    const rows = res.data.logs || [];
    tbody.innerHTML = rows.map(l => `<tr>
      <td>${esc(l.action)}</td>
      <td>${esc(l.affected_record)}</td>
      <td>${esc(l.severity_level)}</td>
      <td>${esc(l.ip_address)}</td>
      <td>${new Date(l.created_at).toLocaleString()}</td>
    </tr>`).join('') || '<tr><td colspan="5">No logs</td></tr>';
  }

  function renderPagination(page) {
    const ul = document.getElementById('students-pagination');
    ul.innerHTML = '';
    for (let i = 1; i <= Math.max(page, page + 1); i++) {
      if (i > page + 2) break;
      const li = document.createElement('li');
      if (i === page) li.className = 'active';
      li.innerHTML = `<a href="#">${i}</a>`;
      li.querySelector('a').addEventListener('click', (e) => {
        e.preventDefault();
        currentPage = i;
        loadStudents();
      });
      ul.appendChild(li);
    }
  }

  function esc(s) {
    if (s == null) return '';
    const d = document.createElement('div');
    d.textContent = String(s);
    return d.innerHTML;
  }

  init();
})();
