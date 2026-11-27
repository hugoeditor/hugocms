// Ländercodes: ISO 3166-1 alpha-3 (so liefert sie die Search Console) → alpha-2
// (so erwartet sie Intl.DisplayNames). Dicht gepackt: je Eintrag fünf Zeichen,
// drei klein für alpha-3 und zwei groß für alpha-2. Stand der Zuordnung: ISO 3166-1,
// ergänzt um „xkk“ (Kosovo), das Google ohne amtlichen ISO-Code führt.
const PACKED =
  'abwAWafgAFagoAOaiaAIalaAXalbALandADareAEargARarmAMasmASataAQatfTFatgAGausAUautATazeAZbdiBIbelBEbenBJ' +
  'besBQbfaBFbgdBDbgrBGbhrBHbhsBSbihBAblmBLblrBYblzBZbmuBMbolBObraBRbrbBBbrnBNbtnBTbvtBVbwaBWcafCFcanCA' +
  'cckCCcheCHchlCLchnCNcivCIcmrCMcodCDcogCGcokCKcolCOcomKMcpvCVcriCRcubCUcuwCWcxrCXcymKYcypCYczeCZdeuDE' +
  'djiDJdmaDMdnkDKdomDOdzaDZecuECegyEGeriEReshEHespESestEEethETfinFIfjiFJflkFKfraFRfroFOfsmFMgabGAgbrGB' +
  'geoGEggyGGghaGHgibGIginGNglpGPgmbGMgnbGWgnqGQgrcGRgrdGDgrlGLgtmGTgufGFgumGUguyGYhkgHKhmdHMhndHNhrvHR' +
  'htiHThunHUidnIDimnIMindINiotIOirlIEirnIRirqIQislISisrILitaITjamJMjeyJEjorJOjpnJPkazKZkenKEkgzKGkhmKH' +
  'kirKIknaKNkorKRkwtKWlaoLAlbnLBlbrLRlbyLYlcaLClieLIlkaLKlsoLSltuLTluxLUlvaLVmacMOmafMFmarMAmcoMCmdaMD' +
  'mdgMGmdvMVmexMXmhlMHmkdMKmliMLmltMTmmrMMmneMEmngMNmnpMPmozMZmrtMRmsrMSmtqMQmusMUmwiMWmysMYmytYTnamNA' +
  'nclNCnerNEnfkNFngaNGnicNIniuNUnldNLnorNOnplNPnruNRnzlNZomnOMpakPKpanPApcnPNperPEphlPHplwPWpngPGpolPL' +
  'priPRprkKPprtPTpryPYpsePSpyfPFqatQAreuRErouROrusRUrwaRWsauSAsdnSDsenSNsgpSGsgsGSshnSHsjmSJslbSBsleSL' +
  'slvSVsmrSMsomSOspmPMsrbRSssdSSstpSTsurSRsvkSKsvnSIsweSEswzSZsxmSXsycSCsyrSYtcaTCtcdTDtgoTGthaTHtjkTJ' +
  'tklTKtkmTMtlsTLtonTOttoTTtunTNturTRtuvTVtwnTWtzaTZugaUGukrUAumiUMuryUYusaUSuzbUZvatVAvctVCvenVEvgbVG' +
  'virVIvnmVNvutVUwlfWFwsmWSyemYEzafZAzmbZMzweZWxkkXK'

const ALPHA2 = new Map()
for (let i = 0; i < PACKED.length; i += 5) {
  ALPHA2.set(PACKED.slice(i, i + 3), PACKED.slice(i + 3, i + 5))
}

// Ländername in der Oberflächensprache; unbekannte Codes erscheinen in
// Großbuchstaben, damit auch ein neuer Code sichtbar bleibt.
export function countryName(alpha3, locale) {
  const code = String(alpha3 || '').toLowerCase()
  const alpha2 = ALPHA2.get(code)
  if (alpha2) {
    try {
      const name = new Intl.DisplayNames([locale], { type: 'region' }).of(alpha2)
      if (name && name !== alpha2) return name
    } catch {
      // Intl.DisplayNames fehlt oder kennt die Sprache nicht — Rückfall unten.
    }
  }
  return code.toUpperCase()
}
