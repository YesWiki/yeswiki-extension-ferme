/* The farm's creation form: the address kept to a slug, the screenshot of the chosen theme, and the access account of a protected wiki. */
ywInitEach('[data-ferme-form]', (block) => {
  const slug = block.querySelector('[data-ferme-slug]')
  if (slug) {
    slug.addEventListener('input', () => {
      const cleaned = slug.value.replace(/[^a-zA-Z0-9_-]/g, '')
      if (cleaned !== slug.value) slug.value = cleaned
    })
  }

  const showScreenshot = () => {
    const checked = block.querySelector('[data-ferme-theme]:checked')
    block.querySelectorAll('[data-ferme-screenshot]').forEach((image) => {
      image.hidden = !checked || image.dataset.fermeScreenshot !== checked.dataset.fermeTheme
    })
  }

  const access = block.querySelector('[data-ferme-access]')
  const showAccess = () => {
    if (!access) return
    const chosen = block.querySelector('input[name="yeswiki-farm-acls"]:checked') || block.querySelector('input[type="hidden"][name="yeswiki-farm-acls"]')
    const needed = Boolean(chosen && chosen.hasAttribute('data-ferme-create-user'))
    access.hidden = !needed
    access.querySelectorAll('input').forEach((input) => { input.disabled = !needed })
  }

  block.addEventListener('change', () => {
    showScreenshot()
    showAccess()
  })
  showScreenshot()
  showAccess()
})
