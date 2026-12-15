
<?php require_once ("../meta/my-registration-$lang.php");?>

<style>

/* ===================================================================== */
/* ============ MY REGISTRATION (guest confirm / manage page) ========== */
/* ===================================================================== */

.myreg-shell {
    margin-top: 108px;
    padding: 0 15px 60px;
    display: flex;
    justify-content: center;
}

.myreg-card {
    width: 100%;
    max-width: 640px;
    background: var(--course-module);
    border-radius: 15px;
    padding: 25px;
    text-align: center;
    box-sizing: border-box;
}

.myreg-photo {
    width: 100%;
    max-height: 260px;
    object-fit: cover;
    border-radius: 10px;
    margin-bottom: 15px;
}

.myreg-title {
    margin-bottom: 5px;
}

.myreg-meta {
    color: var(--subdued-text);
    margin-top: 0;
}

.myreg-status {
    margin: 20px 0;
}

.myreg-button {
    display: inline-block;
    width: 100%;
    max-width: 360px;
    margin: 10px auto;
    box-sizing: border-box;
    text-decoration: none;
    cursor: pointer;
}

.myreg-join-link {
    font-size: 1.2em;
    font-weight: bold;
}

.myreg-error {
    color: #d9534f;
}

.myreg-account {
    margin-top: 30px;
    padding-top: 20px;
    border-top: 1px solid var(--subdued-text);
}

.myreg-small {
    font-size: 0.9em;
    color: var(--subdued-text);
}

.myreg-cancel-form {
    margin-top: 30px;
}

.myreg-cancel-button {
    background: none;
    border: none;
    color: var(--subdued-text);
    text-decoration: underline;
    cursor: pointer;
    font-size: 0.9em;
}

.myreg-cancel-button:hover {
    color: #d9534f;
}

</style>

<?php require_once ("../header-2026.php");?>
