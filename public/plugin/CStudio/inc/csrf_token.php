<?php

declare(strict_types=1);

function savedCSRFToken($iduser)
{
    $cotk = '';
    $iduser = (int) $iduser;

    if ($iduser > 0) {
        $VDB = new VirtualDatabase();
        $cotk = $VDB->fetchValue('SELECT token FROM plugin_oel_tools_token WHERE id_user = :user', 'token', ['user' => $iduser]);
    }

    if ('-1' == $cotk || '' == $cotk || null === $cotk) {
        if (isset($_SESSION['csrf_token']) && '' != $_SESSION['csrf_token']) {
            $cotk = $_SESSION['csrf_token'];
        } else {
            $cotk = '-2';
        }
    }

    return $cotk;
}

function generateCSRFToken($iduser)
{
    $VDB = new VirtualDatabase();
    $iduser = (int) $iduser;

    $cotk = '-1';

    $date = date('Ymd');
    $prefix = $date.'xx';

    $VDB->execute(
        'DELETE FROM plugin_oel_tools_token WHERE token NOT LIKE :prefix AND id_user = :user',
        ['prefix' => $prefix.'%', 'user' => $iduser]
    );

    if (isset($_SESSION['csrf_token']) && '' != $_SESSION['csrf_token']) {
        $cotk = $_SESSION['csrf_token'];
        if (!str_starts_with($cotk, $prefix)) {
            unset($_SESSION['csrf_token']);
        }
    }

    if ($iduser > 0) {
        $cotk = $VDB->fetchValue('SELECT token FROM plugin_oel_tools_token WHERE id_user = :user', 'token', ['user' => $iduser]);

        if ('-1' == $cotk || '' == $cotk || null === $cotk) {
            $newToken = uuidToken(28);

            $newToken = $date.'xx'.$newToken;

            // The table has no unique key on id_user: REPLACE INTO was a plain INSERT.
            $result = $VDB->insertRow('plugin_oel_tools_token', ['id_user' => $iduser, 'token' => $newToken]);

            if ($result) {
                $cotk = $newToken;
            } else {
                error_log("CSRF Token: Failed to insert token for user $iduser");
                $cotk = '-1';
            }
        }

        if ('-1' != $cotk && '' != $cotk && null != $cotk) {
            $_SESSION['csrf_token'] = $cotk;
        }
    }

    return $cotk;
}

function validateCSRFToken($oel_token, $iduser)
{
    $iduser = (int) $iduser;
    $oel_token = (string) $oel_token;

    // Reject anonymous callers and empty / sentinel tokens outright.
    // Without this guard, savedCSRFToken(0) returns the literal '-2',
    // letting any request that ships cotk=-2 satisfy the CSRF check.
    if ($iduser <= 0 || '' === $oel_token || '-1' === $oel_token || '-2' === $oel_token) {
        return false;
    }

    $ctr_token = savedCSRFToken($iduser);

    if ('' === (string) $ctr_token || '-1' === (string) $ctr_token || '-2' === (string) $ctr_token) {
        return false;
    }

    return hash_equals((string) $ctr_token, $oel_token);
}

function uuidToken($length)
{
    return bin2hex(random_bytes((int) ceil($length / 2)));
}
