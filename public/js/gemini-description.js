// gemini-description.js

document.addEventListener('DOMContentLoaded', function() {
    const nomInput = document.getElementById('nom_produit');
    const descInput = document.getElementById('description');

    if (nomInput && descInput) {
        nomInput.addEventListener('blur', function() {
            const nom = nomInput.value;
            if (nom && !descInput.value) {
                fetch('generate_description.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'nom_produit=' + encodeURIComponent(nom)
                })
                .then(response => response.json())
                .then(data => {
                    if (data.description) {
                        descInput.value = data.description;
                    }
                });
            }
        });
    }
});
