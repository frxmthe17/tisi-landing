// Tisi лендинг: вкладки продукта и появление блоков при прокрутке. Без зависимостей.
document.documentElement.classList.add('js')

// Вкладки «Расписание / Пациенты / …»: стрелки ← → переключают, как в обычном tablist.
const tabs = [...document.querySelectorAll('.tabs [role=tab]')]
const panes = [...document.querySelectorAll('.screen [data-pane]')]
const caps = [...document.querySelectorAll('.tab-caption [data-cap]')]
function select(tab) {
  tabs.forEach((t) => { const on = t === tab; t.setAttribute('aria-selected', on); t.tabIndex = on ? 0 : -1 })
  panes.forEach((p) => { p.hidden = p.dataset.pane !== tab.dataset.tab })
  caps.forEach((c) => { c.hidden = c.dataset.cap !== tab.dataset.tab })
}
tabs.forEach((t, i) => {
  t.tabIndex = t.getAttribute('aria-selected') === 'true' ? 0 : -1
  t.addEventListener('click', () => select(t))
  t.addEventListener('keydown', (e) => {
    const d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0
    if (!d) return
    const next = tabs[(i + d + tabs.length) % tabs.length]
    next.focus(); select(next)
  })
})

// Появление при прокрутке
const io = new IntersectionObserver((entries) => {
  for (const e of entries) if (e.isIntersecting) { e.target.classList.add('is-in'); io.unobserve(e.target) }
}, { threshold: 0.15 })
document.querySelectorAll('.reveal, .bars').forEach((el) => io.observe(el))

// ---------- форма заявки (FormSubmit → почта) ----------
;(() => {
  const form = document.getElementById('apply-form')
  if (!form) return
  const done = document.getElementById('apply-done')
  const status = form.querySelector('.apply__status')
  const btn = form.querySelector('button[type=submit]')
  const phone = form.querySelector('#f-phone')

  // маска +7 (XXX) XXX-XX-XX
  const fmt = (v) => {
    let d = v.replace(/\D/g, '')
    if (d.startsWith('8')) d = '7' + d.slice(1)
    if (d && !d.startsWith('7')) d = '7' + d
    d = d.slice(0, 11)
    const p = [d.slice(1, 4), d.slice(4, 7), d.slice(7, 9), d.slice(9, 11)]
    let out = d ? '+7' : ''
    if (p[0]) out += ' (' + p[0] + (p[0].length === 3 ? ')' : '')
    if (p[1]) out += ' ' + p[1]
    if (p[2]) out += '-' + p[2]
    if (p[3]) out += '-' + p[3]
    return out
  }
  phone.addEventListener('input', () => { phone.value = fmt(phone.value); phone.removeAttribute('aria-invalid') })
  form.querySelectorAll('input').forEach((i) => i.addEventListener('input', () => {
    i.removeAttribute('aria-invalid'); i.closest('.consent')?.classList.remove('is-invalid')
  }))

  const setStatus = (text, err) => { status.textContent = text; status.classList.toggle('is-error', !!err) }

  form.addEventListener('submit', async (e) => {
    e.preventDefault()
    let firstBad = null
    for (const el of form.querySelectorAll('[required]')) {
      let ok = el.type === 'checkbox' ? el.checked : el.value.trim().length > 1
      if (el === phone) ok = phone.value.replace(/\D/g, '').length === 11
      if (!ok) {
        if (el.type === 'checkbox') el.closest('.consent').classList.add('is-invalid')
        else el.setAttribute('aria-invalid', 'true')
        firstBad ||= el
      }
    }
    if (firstBad) {
      setStatus(firstBad === phone ? 'Проверьте номер телефона' : 'Заполните отмеченные поля', true)
      firstBad.focus()
      return
    }
    if (form._honey.value) return

    btn.disabled = true
    setStatus('Отправляем…')
    try {
      const data = Object.fromEntries(new FormData(form))
      data['Страница'] = location.href
      const res = await fetch(form.action.replace('formsubmit.co/', 'formsubmit.co/ajax/'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(data),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok || String(json.success) === 'false') throw new Error(json.message || res.status)
      form.hidden = true
      done.hidden = false
      done.scrollIntoView({ behavior: 'smooth', block: 'center' })
    } catch (err) {
      setStatus('Не получилось отправить. Попробуйте ещё раз или напишите нам в WhatsApp.', true)
      btn.disabled = false
    }
  })
})()
