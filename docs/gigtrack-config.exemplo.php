<?php
/**
 * GigTrack — configuração do servidor de PRODUÇÃO (Hostinger).
 *
 * Copie este arquivo para UM NÍVEL ACIMA da public_html, com o nome gigtrack-config.php:
 *   /home/<usuário>/domains/gigtrack.com.br/gigtrack-config.php
 * Assim ele fica fora do site (ninguém baixa pelo navegador) e fora do Git.
 *
 * Os dados do banco aparecem no hPanel → Bancos de dados → MySQL.
 */
return [
    'APP_ENV'      => 'producao',
    'DB_HOST'      => 'localhost',
    'DB_PORT'      => '3306',
    'DB_NAME'      => 'u000000000_gigtrack',
    'DB_USER'      => 'u000000000_gigtrack',
    'DB_PASS'      => 'SENHA-DO-BANCO',
    // 48 caracteres aleatórios; assina os links dos arquivos. Não mude depois de publicar.
    'APP_SECRET'   => 'TROQUE-POR-UMA-CHAVE-ALEATORIA-DE-48-CARACTERES',
    // pasta dos logos e anexos, fora da public_html
    'STORAGE_DIR'  => '/home/<usuário>/domains/gigtrack.com.br/gigtrack-arquivos',
    'LOGIN_DOMAIN' => 'gigtrack.com.br',
    'SESSION_DAYS' => '30',
    'APP_URL'      => 'https://gigtrack.com.br',
    // para onde vão os avisos de "nova conta aguardando liberação" (vários: separe por vírgula)
    'ADMIN_NOTIFY_EMAIL' => 'contato@gigtrack.com.br',
];
// A senha do e-mail fica em outro arquivo, gigtrack-email.php, na mesma pasta:
//   <?php return ['MAIL_USER' => 'naoresponda@gigtrack.com.br', 'MAIL_PASS' => 'SENHA-DA-CAIXA'];
// (servidor smtp.hostinger.com, porta 465/SSL já são o padrão)
