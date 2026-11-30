
// Espera a que el DOM esté completamente cargado
document.addEventListener('DOMContentLoaded', function() {
    // Obtiene referencias a los elementos del formulario
    const form = document.querySelector('form');
    const guardarBtn = document.querySelector('button[name="guardar"]');
    const camposObligatorios = document.querySelectorAll('select[required]');
    
    // Inicializa el estado de los campos
    inicializarCampos();
    
    // Añade event listeners para validación
    camposObligatorios.forEach(campo => {
        campo.addEventListener('blur', validarCampo);
        campo.addEventListener('change', validarCampo);
    });
    
    // Añade event listener para el envío del formulario
    form.addEventListener('submit', manejarEnvioFormulario);
});

// Inicializa los campos y el estado inicial
function inicializarCampos() {
    const camposObligatorios = document.querySelectorAll('select[required]');
    camposObligatorios.forEach(campo => {
        // Crea y agrega el contenedor para mensajes de error
        if (!campo.nextElementSibling || !campo.nextElementSibling.classList.contains('error-message')) {
            const errorMsg = document.createElement('span');
            errorMsg.classList.add('error-message');
            errorMsg.style.display = 'none';
            campo.parentNode.appendChild(errorMsg);
        }
    });
}

// Valida un campo individual
function validarCampo(e) {
    const campo = e.target;
    const esValido = campo.value.trim() !== '';
    const errorMsg = campo.parentNode.querySelector('.error-message');
    
    if (esValido) {
        campo.classList.remove('error-input', 'is-invalid');
        campo.classList.add('is-valid');
        if (errorMsg) {
            errorMsg.style.display = 'none';
        }
    } else {
        campo.classList.remove('is-valid');
        campo.classList.add('error-input', 'is-invalid');
        if (errorMsg) {
            errorMsg.textContent = 'Este campo es obligatorio';
            errorMsg.style.display = 'block';
        }
    }
}

// Maneja el envío del formulario para evitar múltiples clics
function manejarEnvioFormulario(e) {
    const guardarBtn = document.querySelector('button[name="guardar"]');
    
    // Deshabilita el botón y cambia su texto
    guardarBtn.disabled = true;
    guardarBtn.textContent = 'Guardando...';
}
