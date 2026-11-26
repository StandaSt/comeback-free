/* Účel: Přenese soubor HR do rozepsané zprávy přes chráněné stažení ve stejném IS. */
export async function hrDokumentPriloha(params, rootUrl, limit) {
    const id = params.get('hr_dokument') || '';
    const version = params.get('hr_verze') || '';
    if (!/^\d+$/.test(id) || !/^\d+$/.test(version)) throw new Error('Odkaz na dokument HR není platný.');
    const url = new URL('hr/hr_download/hr_dokument.php', rootUrl);
    url.search = new URLSearchParams({id_dokument:id, verze:version, stahnout:'1'});
    const response = await fetch(url, {credentials:'same-origin', cache:'no-store'});
    const disposition = response.headers.get('Content-Disposition') || '';
    const name = disposition.match(/^attachment; filename\*=UTF-8''(.+)$/i);
    if (!response.ok || !name) throw new Error('Dokument již není dostupný nebo k němu nemáte přístup.');
    if (Number(response.headers.get('Content-Length')) > limit) {
        await response.body?.cancel();
        throw new Error('Dokument překračuje limit přílohy '+(limit/1048576)+' MB.');
    }
    const file = await response.blob();
    if (!file.size || file.size > limit) throw new Error('Dokument je prázdný nebo překračuje limit přílohy.');
    return new File([file], decodeURIComponent(name[1]), {type:file.type});
}
