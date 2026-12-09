<VirtualHost *:__PORT__>
    DocumentRoot "__DOCROOT__"
    DirectoryIndex index.php index.html

    <Directory "__DOCROOT__">
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    <FilesMatch \.php$>
        SetHandler "proxy:fcgi://127.0.0.1:9000"
    </FilesMatch>

    ErrorLog "__LOG_DIR__/openemr_fpm_error.log"
    CustomLog "__LOG_DIR__/openemr_fpm_access.log" common
</VirtualHost>
