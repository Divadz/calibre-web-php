-- Cahier des charges §5.7 : envoi vers liseuse Kindle par email (conversion faite côté
-- serveurs Amazon à réception, aucune dépendance à un adaptateur de conversion local).
ALTER TABLE users ADD COLUMN kindle_email TEXT;
