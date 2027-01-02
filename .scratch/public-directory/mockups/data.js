// Contenu fictif : aucune de ces sociétés n'existe.
const MEMBERS = [
  { name: 'L’Atelier du Rucher', town: 'Cahors', dept: '46', site: 'atelier-du-rucher.example', until: '14 mars 2028', products: [
    ['Savon au miel', 'savon'], ['Baume à la propolis', 'corps', '30 septembre 2027'], ['Lait de toilette', 'visage'] ] },
  { name: 'Savonnerie des Trois Ponts', town: 'Quimper', dept: '29', site: 'savonnerie-trois-ponts.example', until: '1er juin 2027', products: [
    ['Savon aux algues', 'savon'], ['Shampooing solide à l’ortie', 'savon'], ['Savon à barbe', 'savon', '31 mars 2027'] ] },
  { name: 'Baume et Bruyère', town: 'Guéret', dept: '23', site: 'baume-et-bruyere.example', until: '20 janvier 2028', products: [
    ['Baume à lèvres', 'corps'], ['Crème pour les mains', 'corps'] ] },
  { name: 'La Cuve à Froid', town: 'Arles', dept: '13', site: 'la-cuve-a-froid.example', until: '9 septembre 2027', products: [
    ['Savon à l’huile d’olive', 'savon'], ['Savon à l’argile verte', 'savon'], ['Huile de soin au calendula', 'corps'], ['Stick solaire minéral', 'solaire', '15 août 2027'] ] },
  { name: 'Maison Tilleul', town: 'Annecy', dept: '74', site: 'maison-tilleul.example', until: '28 février 2028', products: [
    ['Eau florale de tilleul', 'visage'], ['Crème de jour', 'visage', '31 décembre 2027'], ['Savon doux au tilleul', 'savon'] ] },
  { name: 'Argile et Compagnie', town: 'Vichy', dept: '03', site: 'argile-et-compagnie.example', until: '11 novembre 2027', products: [
    ['Masque à l’argile rose', 'visage'], ['Dentifrice solide', 'savon'] ] },
  { name: 'Les Savons du Marais', town: 'La Rochelle', dept: '17', site: 'savons-du-marais.example', until: '3 avril 2027', products: [
    ['Savon au sel de mer', 'savon'], ['Gommage au sel', 'corps'] ] },
  { name: 'Herbes de Combe', town: 'Die', dept: '26', site: 'herbes-de-combe.example', until: '17 octobre 2027', products: [
    ['Huile de massage à l’arnica', 'corps'], ['Savon à la lavande', 'savon'], ['Eau florale de lavande', 'visage'] ] },
  { name: 'Atelier Lichen', town: 'Bastia', dept: '2B', site: 'atelier-lichen.example', until: '6 mai 2027', products: [
    ['Huile à l’immortelle', 'visage'], ['Savon au myrte', 'savon'] ] },
  { name: 'L’Écume Blanche', town: 'Dunkerque', dept: '59', site: 'ecume-blanche.example', until: '22 juillet 2027', products: [
    ['Savon au lait de chèvre', 'savon'], ['Lait pour le corps', 'corps'] ] },
  { name: 'Laboratoire Vert-Pré', town: 'Colmar', dept: '68', site: 'laboratoire-vert-pre.example', until: '30 août 2027', products: [
    ['Crème solaire minérale', 'solaire'], ['Sérum à l’onagre', 'visage'], ['Déodorant solide', 'corps', '30 juin 2027'] ] },
  { name: 'Simples et Racines', town: 'Le Puy-en-Velay', dept: '43', site: null, until: '12 décembre 2027', products: [
    ['Baume à la consoude', 'corps'], ['Savon à l’avoine', 'savon'] ] },
].map((m) => ({ ...m, products: m.products.map(([name, type, derogation]) => ({ name, type, derogation: derogation ?? null })) }));
const TYPES = { savon: 'Savons et hygiène', corps: 'Soins du corps', visage: 'Soins du visage', solaire: 'Protection solaire' };
const DEPARTMENTS = [["01", "Ain", 9, 6], ["02", "Aisne", 8, 1], ["03", "Allier", 7, 6], ["04", "Alpes-de-Haute-Provence", 10, 10], ["05", "Hautes-Alpes", 11, 9], ["06", "Alpes-Maritimes", 11, 10], ["07", "Ardèche", 9, 9], ["08", "Ardennes", 9, 1], ["09", "Ariège", 6, 11], ["10", "Aube", 8, 3], ["11", "Aude", 7, 11], ["12", "Aveyron", 7, 9], ["13", "Bouches-du-Rhône", 9, 11], ["14", "Calvados", 3, 2], ["15", "Cantal", 7, 8], ["16", "Charente", 4, 7], ["17", "Charente-Maritime", 3, 7], ["18", "Cher", 7, 5], ["19", "Corrèze", 6, 8], ["21", "Côte-d'Or", 9, 5], ["22", "Côtes-d'Armor", 1, 3], ["23", "Creuse", 6, 7], ["24", "Dordogne", 5, 8], ["25", "Doubs", 10, 5], ["26", "Drôme", 10, 9], ["27", "Eure", 4, 2], ["28", "Eure-et-Loir", 5, 3], ["29", "Finistère", 0, 3], ["2A", "Corse-du-Sud", 12, 12], ["2B", "Haute-Corse", 12, 11], ["30", "Gard", 8, 10], ["31", "Haute-Garonne", 5, 11], ["32", "Gers", 4, 10], ["33", "Gironde", 4, 8], ["34", "Hérault", 7, 10], ["35", "Ille-et-Vilaine", 2, 4], ["36", "Indre", 6, 6], ["37", "Indre-et-Loire", 5, 5], ["38", "Isère", 9, 8], ["39", "Jura", 10, 6], ["40", "Landes", 3, 10], ["41", "Loir-et-Cher", 6, 4], ["42", "Loire", 8, 7], ["43", "Haute-Loire", 8, 8], ["44", "Loire-Atlantique", 2, 5], ["45", "Loiret", 7, 4], ["46", "Lot", 6, 9], ["47", "Lot-et-Garonne", 5, 9], ["48", "Lozère", 8, 9], ["49", "Maine-et-Loire", 4, 5], ["50", "Manche", 3, 3], ["51", "Marne", 9, 3], ["52", "Haute-Marne", 9, 4], ["53", "Mayenne", 3, 4], ["54", "Meurthe-et-Moselle", 10, 2], ["55", "Meuse", 9, 2], ["56", "Morbihan", 1, 4], ["57", "Moselle", 11, 2], ["58", "Nièvre", 8, 5], ["59", "Nord", 8, 0], ["60", "Oise", 6, 1], ["61", "Orne", 4, 3], ["62", "Pas-de-Calais", 7, 0], ["63", "Puy-de-Dôme", 7, 7], ["64", "Pyrénées-Atlantiques", 3, 11], ["65", "Hautes-Pyrénées", 4, 11], ["66", "Pyrénées-Orientales", 8, 11], ["67", "Bas-Rhin", 11, 3], ["68", "Haut-Rhin", 11, 4], ["69", "Rhône", 9, 7], ["70", "Haute-Saône", 10, 4], ["71", "Saône-et-Loire", 8, 6], ["72", "Sarthe", 4, 4], ["73", "Savoie", 10, 8], ["74", "Haute-Savoie", 10, 7], ["75", "Paris", 7, 2], ["76", "Seine-Maritime", 4, 1], ["77", "Seine-et-Marne", 8, 2], ["78", "Yvelines", 5, 2], ["79", "Deux-Sèvres", 4, 6], ["80", "Somme", 6, 0], ["81", "Tarn", 6, 10], ["82", "Tarn-et-Garonne", 5, 10], ["83", "Var", 10, 11], ["84", "Vaucluse", 9, 10], ["85", "Vendée", 3, 6], ["86", "Vienne", 5, 6], ["87", "Haute-Vienne", 5, 7], ["88", "Vosges", 10, 3], ["89", "Yonne", 8, 4], ["90", "Territoire de Belfort", 11, 5], ["91", "Essonne", 6, 3], ["92", "Hauts-de-Seine", 6, 2], ["93", "Seine-Saint-Denis", 7, 1], ["94", "Val-de-Marne", 7, 3], ["95", "Val-d'Oise", 5, 1]];
// Sceau redessiné pour les maquettes ; la vraie page utilisera le fichier d'origine.
const LOGO = `<svg viewBox="0 0 200 200" role="img" aria-label="Nouvelle Cosmétique, cosmétiques biologiques" class="logo"><path d="M191.2 100.0Q202.8 113.5 188.1 123.6Q195.8 139.7 179.0 145.6Q182.3 163.1 164.5 164.5Q163.1 182.3 145.6 179.0Q139.7 195.8 123.6 188.1Q113.5 202.8 100.0 191.2Q86.5 202.8 76.4 188.1Q60.3 195.8 54.4 179.0Q36.9 182.3 35.5 164.5Q17.7 163.1 21.0 145.6Q4.2 139.7 11.9 123.6Q-2.8 113.5 8.8 100.0Q-2.8 86.5 11.9 76.4Q4.2 60.3 21.0 54.4Q17.7 36.9 35.5 35.5Q36.9 17.7 54.4 21.0Q60.3 4.2 76.4 11.9Q86.5 -2.8 100.0 8.8Q113.5 -2.8 123.6 11.9Q139.7 4.2 145.6 21.0Q163.1 17.7 164.5 35.5Q182.3 36.9 179.0 54.4Q195.8 60.3 188.1 76.4Q202.8 86.5 191.2 100.0Z" fill="#111"/><circle cx="100" cy="100" r="82" fill="#fff"/><circle cx="100" cy="100" r="54" fill="none" stroke="#111" stroke-width="1.6"/><circle cx="100" cy="100" r="79" fill="none" stroke="#111" stroke-width="1.6"/><path id="arc-top" d="M38.5 100a61.5 61.5 0 0 1 123 0" fill="none"/><path id="arc-bottom" d="M28.5 100a71.5 71.5 0 0 0 143 0" fill="none"/><g font-family="Arial,sans-serif" fill="#111"><text font-size="14.5"><textPath href="#arc-top" startOffset="50%" text-anchor="middle" textLength="176">NOUVELLECOSMETIQUE.ORG</textPath></text><text font-size="14.5"><textPath href="#arc-bottom" startOffset="50%" text-anchor="middle" textLength="200">COSMÉTIQUES BIOLOGIQUES</textPath></text><text x="100" y="114" font-size="39" font-weight="700" text-anchor="middle">BIO</text></g></svg>`;
const deptName = (code) => DEPARTMENTS.find((d) => d[0] === code)[1];
const plain = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[’']/g, ' ').toLowerCase().trim();
const esc = (s) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
const matches = (text, query) => plain(query).split(/\s+/).every((word) => plain(text).includes(word));
const siteLink = (m) => (m.site ? `<a class="site" href="#" data-fake>${m.site}</a>` : '');

document.querySelectorAll('[data-logo]').forEach((place) => { place.outerHTML = LOGO; });
document.addEventListener('click', (e) => { if (e.target.closest('[data-fake]')) { e.preventDefault(); } });

// Barre propre aux maquettes, absente de la vraie page.
const bar = document.createElement('div');
bar.innerHTML = `<style>
  .mock{position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:50;display:flex;gap:4px;padding:5px;border-radius:10px;background:#fff;border:1px solid #c9d1ca;font:500 14px/1 system-ui,sans-serif;white-space:nowrap}
  .mock a{padding:9px 12px;border-radius:6px;color:#26362e;text-decoration:none}.mock a[aria-current]{background:#26362e;color:#fff}
  .mock a:focus-visible{outline:2px solid #26362e;outline-offset:2px} body{padding-bottom:84px}
  @media(max-width:480px){.mock a{padding:9px 8px;font-size:13px}}</style>
  <nav class="mock" aria-label="Maquettes">${[['1-registre', 'Le registre'], ['2-carte', 'La carte'], ['3-etageres', 'Les étagères']].map(([f, t]) => `<a href="${f}.html" ${location.pathname.includes(f) ? 'aria-current="page"' : ''}>${t}</a>`).join('')}</nav>`;
document.body.append(bar);
