# Test de la regle "un commercant = une seule activite"
# A lancer depuis PowerShell, dossier C:\projets_laravel1\annuaire-africain
# (php artisan serve et MySQL doivent etre demarres)

$base = "http://127.0.0.1:8000/api/v1"
$a = @{ Accept = "application/json" }

function Api($method, $path, $body, $headers) {
    try {
        $p = @{ Method = $method; Uri = "$base$path"; Headers = $headers; ContentType = "application/json" }
        if ($body) { $p.Body = $body }
        $res = Invoke-RestMethod @p
        return @{ Code = "OK"; Data = $res }
    } catch {
        $code = 0
        $text = $_.Exception.Message
        if ($_.Exception.Response) {
            $code = [int]$_.Exception.Response.StatusCode
            $text = (New-Object System.IO.StreamReader($_.Exception.Response.GetResponseStream())).ReadToEnd()
        }
        return @{ Code = $code; Data = $text }
    }
}

# Premier identifiant d'une reponse (tableau simple ou reponse paginee { data: [...] })
function PremierId($r) {
    if ($r.Code -ne "OK") { return $null }
    $items = @($r.Data)
    $first = $items | Select-Object -First 1
    if ($first -and $first.id) { return $first.id }
    if ($r.Data.data) {
        $first = @($r.Data.data) | Select-Object -First 1
        if ($first -and $first.id) { return $first.id }
    }
    return $null
}

Write-Host "1) Categorie et pays a utiliser" -ForegroundColor Cyan
$rc = Api GET "/categories" $null $a
$rp = Api GET "/countries" $null $a
$rl = Api GET "/languages" $null $a
$catId = PremierId $rc
$payId = PremierId $rp
$langId = PremierId $rl
Write-Host "   /categories -> code $($rc.Code), premier id = $catId"
Write-Host "   /countries  -> code $($rp.Code), premier id = $payId"
Write-Host "   /languages  -> code $($rl.Code), premier id = $langId"
if (-not $catId) { $catId = 1 }
if (-not $langId) {
    Write-Host "   ECHEC : id de langue introuvable. Debut de la reponse /languages :" -ForegroundColor Red
    ($rl.Data | ConvertTo-Json -Depth 3) | Select-Object -First 12
    exit
}
if (-not $payId) {
    Write-Host "   ECHEC : id de pays introuvable. Debut de la reponse /countries :" -ForegroundColor Red
    ($rp.Data | ConvertTo-Json -Depth 3) | Select-Object -First 12
    exit
}

Write-Host "2) Creation d'un compte commercant de test" -ForegroundColor Cyan
$stamp = Get-Date -Format "yyyyMMddHHmmss"
$email = "commercant.test$stamp@exemple.com"
$reg = '{"name":"Commercant Test","email":"' + $email + '","password":"Test12345!","password_confirmation":"Test12345!","account_type":"merchant","language_id":' + $langId + '}'
$r = Api POST "/register" $reg $a
if ($r.Code -ne "OK") {
    Write-Host "   ECHEC register : HTTP $($r.Code)" -ForegroundColor Red
    Write-Host "   $($r.Data)"
    exit
}
$token = $r.Data.token
if (-not $token) { $token = $r.Data.access_token }
if (-not $token) {
    Write-Host "   Compte cree mais jeton introuvable. Reponse :" -ForegroundColor Red
    $r.Data | Format-List
    exit
}
Write-Host "   Compte $email cree, jeton recu"
$h = @{ Authorization = "Bearer $token"; Accept = "application/json" }

$b = '{"name":"Fiche de test","category_id":' + $catId + ',"country_id":' + $payId + ',"city":"Sao Paulo","address":"Rua X 1"}'

Write-Host "3) Premiere inscription (doit etre acceptee)" -ForegroundColor Cyan
$r1 = Api POST "/businesses" $b $h
if ($r1.Code -eq "OK") {
    Write-Host "   OK : fiche creee, status = $($r1.Data.status)" -ForegroundColor Green
} else {
    Write-Host "   ECHEC : HTTP $($r1.Code) $($r1.Data)" -ForegroundColor Red
    exit
}

Write-Host "4) Deuxieme inscription (doit etre refusee avec 409)" -ForegroundColor Cyan
$r2 = Api POST "/businesses" $b $h
if ($r2.Code -eq 409) {
    Write-Host "   OK : HTTP 409 $($r2.Data)" -ForegroundColor Green
} else {
    Write-Host "   ECHEC : attendu 409, recu $($r2.Code)" -ForegroundColor Red
    Write-Host "   $($r2.Data)"
}

Write-Host "5) Tableau de bord : relations chargees par GET /my-businesses" -ForegroundColor Cyan
$rm = Api GET "/my-businesses" $null $h
if ($rm.Code -ne "OK") {
    Write-Host "   ECHEC : HTTP $($rm.Code) $($rm.Data)" -ForegroundColor Red
} else {
    $liste = @($rm.Data.data)
    foreach ($x in $liste) {
        $nomCat = $x.category.name
        if ($nomCat) {
            Write-Host "   OK : $($x.name), categorie = $nomCat" -ForegroundColor Green
        } else {
            Write-Host "   ECHEC : $($x.name) sans categorie (relation non chargee)" -ForegroundColor Red
        }
    }
    Write-Host "   Nombre de fiches pour ce compte : $($liste.Count) (attendu : 1)"
}

Write-Host ""
Write-Host "Compte de test : $email / Test12345!  (a supprimer plus tard avec sa fiche)"
