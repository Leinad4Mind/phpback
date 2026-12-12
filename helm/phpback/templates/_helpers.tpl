{{- define "phpback.deployment" -}}
{{- printf "%s-php-uservoice" .Release.Name | trunc 63 | trimSuffix "-" -}}
{{- end -}}

{{- define "phpback.phpImage" -}}
{{- if and .Values.image.php.digest (not .Values.image.php.tag) -}}
{{- printf "%s@%s" .Values.image.php.repository .Values.image.php.digest -}}
{{- else -}}
{{- printf "%s:%s" .Values.image.php.repository (.Values.image.php.tag | default (printf "v%s" .Chart.AppVersion)) -}}
{{- end -}}
{{- end -}}

{{- define "phpback.baseURL" -}}
{{- if .Values.app.baseURL -}}
{{- printf "%s/" (.Values.app.baseURL | trimSuffix "/") -}}
{{- else if .Values.ingress.enabled -}}
{{- printf "%s://%s/" (ternary "https" "http" .Values.ingress.tls.enabled) (required "Set ingress.host" .Values.ingress.host) -}}
{{- else -}}
http://localhost:8080/
{{- end -}}
{{- end -}}

{{- define "phpback.env" -}}
- name: CI_ENVIRONMENT
  value: production
- name: app_baseURL
  value: {{ include "phpback.baseURL" . | quote }}
- name: logger_stderr
  value: "true"
{{- $secret := required "Set database.existingSecret" .Values.database.existingSecret }}
{{- $requiredKeys := list "DB_HOST" "DB_NAME" "DB_USER" "DB_PASSWORD" }}
{{- $optionalKeys := list "DB_PORT" "DB_PREFIX" "DB_DRIVER" "DB_PCONNECT" "DB_DEBUG" "DB_CHAR_SET" "DB_COLLAT" "DB_SWAP_PRE" "DB_STRICTON" }}
{{- range concat $requiredKeys $optionalKeys }}
- name: {{ . }}
  valueFrom:
    secretKeyRef:
      name: {{ $secret | quote }}
      key: {{ . }}
      optional: {{ not (has . $requiredKeys) }}
{{- end }}
{{- $phpbb := .Values.phpbb | default dict }}
{{- if $phpbb.enabled }}
- name: phpbbsso_forumUrl
  value: {{ required "Set phpbb.forumUrl" $phpbb.forumUrl | quote }}
{{- if $phpbb.exchangeUrl }}
- name: phpbbsso_exchangeUrl
  value: {{ $phpbb.exchangeUrl | quote }}
{{- end }}
{{- if $phpbb.expectedBoardId }}
- name: phpbbsso_expectedBoardId
  value: {{ $phpbb.expectedBoardId | quote }}
{{- end }}
- name: phpbbsso_clientSecret
  valueFrom:
    secretKeyRef:
      name: {{ required "Set phpbb.existingSecret" $phpbb.existingSecret | quote }}
      key: PHPBACK_SSO_CLIENT_SECRET
{{- end }}
{{- with (.Values.installation | default dict).existingSecret }}
- name: PHPBACK_SETUP_TOKEN
  valueFrom:
    secretKeyRef:
      name: {{ . | quote }}
      key: PHPBACK_SETUP_TOKEN
{{- end }}
{{- with .Values.app.extraEnv }}
{{ toYaml . }}
{{- end }}
{{- end -}}

{{- define "phpback.writableMount" -}}
mountPath: /var/www/html/writable
{{- with .Values.persistence.subPath }}
subPath: {{ . | quote }}
{{- end }}
{{- end -}}
