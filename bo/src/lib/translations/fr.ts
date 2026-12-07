export default {
  "title": "Contenus",
  "permissions": {
    "list": "Consulter les contenus et leurs révisions",
    "edit": "Créer et modifier les contenus",
    "publish": "Publier les contenus"
  },
  "errors": {
    "invalid_request": "Données invalides.",
    "unauthorized": "Session expirée.",
    "forbidden": "Action interdite.",
    "not_found": "Contenu introuvable.",
    "conflict": "Le contenu a changé ou une donnée existe déjà.",
    "unavailable": "Service indisponible."
  }
} as const;
