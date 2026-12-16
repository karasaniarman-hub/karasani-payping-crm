// نقشه مشترک کاراسانی — نشان (Neshan SDK) + fallback OSM
// استفاده: const map = await KMap.create('element-id', {center:[lat,lng], zoom:12}, TOKEN);
window.KMap = {
  apiKey: null,

  async init(token) {
    if (this.apiKey !== null) return this.apiKey;
    try {
      const res = await fetch('/api/companies/map-key', {
        headers: { 'Authorization': 'Bearer ' + token }
      });
      const data = await res.json();
      this.apiKey = (data && data.success && data.key) ? data.key : '';
    } catch (e) { this.apiKey = ''; }
    return this.apiKey;
  },

  // ساخت نقشه: با کلید → نشان، بدون کلید → Leaflet خام + OSM
  async create(elId, opts, token) {
    await this.init(token);
    const center = opts.center || [35.6892, 51.3890];
    const zoom = opts.zoom || 12;
    if (this.apiKey) {
      try {
        return new L.Map(elId, {
          key: this.apiKey, maptype: 'neshan', poi: true, traffic: false,
          center: center, zoom: zoom
        });
      } catch (e) { /* fallback پایین */ }
    }
    const map = L.map(elId, { center: center, zoom: zoom });
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '© OpenStreetMap', maxZoom: 19
    }).addTo(map);
    return map;
  }
};
