import { BatchResult, BatchStore } from "../utils/batchStore.js";
import { DataRenderer } from "../utils/bases.js";
import { displayName, DisplayCategory } from "../utils/display.js";
import { ViewToggle } from "../components/viewToggle.js";
import { hideLoader } from "../components/loader.js";
import { showAlert } from "../components/alerts.js";
import { getImagePreviewElements, clearImageSelection} from "../components/imagePreview.js";
import { createTextTd, createPublicImageTd, createActionButtonTd, withRowSpan } from "../utils/fillable-tables.js";
import { clearInputErrors, showInputErrors, withSubmitLock, getClientField, getClientFields, getCheckedClientFields } from "../utils/forms.js";

// Campos numéricos de cada grupo de almacén: [nombre, ¿admite 0?]
const STORAGE_NUMBER_FIELDS = [
    ["units_use", true],
    ["min_units_use", true],
    ["cabinet_use", false],
    ["shelf_use", false],
    ["drawer_use", false],
    ["units_reserve", true],
    ["min_units_reserve", true],
    ["shelf_reserve", false],
];

// Muestra los campos de los almacenes marcados. Garantiza que siempre haya uno marcado
function renderStorageGroups(form, lastToggled = null) {
    const checkboxes = getClientFields(form, "storage");

    const mustCorrect = !checkboxes.some(cb => cb.checked);
    if (mustCorrect) (lastToggled ?? checkboxes[0]).checked = true;

    checkboxes.forEach(cb => {
        const group = form.querySelector(`.storage-group[data-storage="${cb.value}"]`);
        group.hidden = !cb.checked;
    });

    return mustCorrect;
}

// Valida los campos de un almacén y devuelve sus valores
function readStorageGroup(form, storage, errorsMap) {
    const values = {};

    for (const [field, allowZero] of STORAGE_NUMBER_FIELDS) {
        const key = `${storage}.${field}`;
        const raw = getClientField(form, key).value.trim();
        const number = Number(raw);

        if (raw === "" || !Number.isInteger(number) || (allowZero ? number < 0 : number <= 0))
            errorsMap[key] = allowZero ? "Debe ser un entero ≥ 0." : "Debe ser un entero > 0.";

        values[field] = String(number);
    }

    const cabinetKey = `${storage}.cabinet_reserve`;
    const cabinet_reserve = getClientField(form, cabinetKey).value.trim();
    if (!cabinet_reserve)
        errorsMap[cabinetKey] = "El armario de reserva es obligatorio.";
    else if (cabinet_reserve.length > 30)
        errorsMap[cabinetKey] = "El armario de reserva no puede superar 30 caracteres.";
    values.cabinet_reserve = cabinet_reserve;

    return values;
}

// Busca en el lote materiales que choquen con el nuevo: mismo nombre o misma ubicación
// (armario-balda-cajón) dentro de un mismo almacén.
function findBatchConflict(item, batch) {
    const errors = {};

    // Sin distinguir mayúsculas ni acentos, como harían las collations habituales de la BD.
    const sameName = (a, b) => a.localeCompare(b, "es", { sensitivity: "base" }) === 0;
    // Los valores del formulario son strings: "01" y "1" son el mismo cajón.
    const sameNumber = (a, b) => Number(a) === Number(b);

    if (batch.some(other => sameName(other.name, item.name)))
        errors.name = "Ya hay un material con ese nombre en el lote.";

    for (const [storage, group] of Object.entries(item.storages)) {
        const clash = batch.find(other => {
            const used = other.storages?.[storage];
            return used
                && sameNumber(used.cabinet_use, group.cabinet_use)
                && sameNumber(used.shelf_use, group.shelf_use)
                && sameNumber(used.drawer_use, group.drawer_use);
        });

        if (clash) {
            const location = `${group.cabinet_use}-${group.shelf_use}-${group.drawer_use}`;
            errors[`${storage}.drawer_use`] = `El cajón ${location} ya lo usa "${clash.name}" en el lote.`;
        }
    }

    return errors;
}

// Captura y valida los datos del formulario y añade el material al lote.
async function addMaterial() {
    const errorsMap = {};
    const form = document.form;

    clearInputErrors(form); // Limpiar posibles errores anteriores.

    // Validaciones del formulario.
    const name = getClientField(form, "name").value.trim();
    if (!name)
        errorsMap.name = "El nombre es obligatorio.";
    else if (name.length > 60)
        errorsMap.name = "El nombre no puede superar 60 caracteres.";

    const description = getClientField(form, "description").value.trim();
    if (!description)
        errorsMap.description = "La descripción es obligatoria.";
    else if (description.length > 255)
        errorsMap.description = "La descripción no puede superar 255 caracteres.";

    const selectedStorages = getCheckedClientFields(form, "storage").map(cb => cb.value);
    if (selectedStorages.length === 0)
        errorsMap.storage = "Debes seleccionar al menos un almacén.";

    const storages = {};
    selectedStorages.forEach(storage => {
        storages[storage] = readStorageGroup(form, storage, errorsMap);
    });

    // Procesar imagen si existe.
    const image = getClientField(form, "image").files[0];
    if (image) {
        if (!['image/jpeg', 'image/png'].includes(image.type)) {
            errorsMap.image = "Solo JPG o PNG.";
        } else if (image.size > 4 * 1024 * 1024) {
            errorsMap.image = "La imagen no puede pesar más de 4 MB.";
        }
    }

    Object.assign(errorsMap, findBatchConflict({ name, storages }, store.getAll()));

    if (Object.keys(errorsMap).length > 0) {
        showInputErrors(form, errorsMap, true);
        return;
    }

    // Si hay imagen y es válida, subirla temporalmente al servidor
    let tempPath = null;
    if (image) {
        tempPath = await uploadTempImage(image);

        if (!tempPath) {
            showAlert("alert-error", "Error al procesar la imagen en el servidor.");
            return;
        }
    }

    // Se crea un objeto con los datos del material.
    const newMaterial = {
        name: name,
        description: description,
        temp_image_path: tempPath,
        storages: storages
    };

    const result = store.add(Date.now(), newMaterial);
    if (result === BatchResult.DUPLICATE) {
        showAlert("alert-warning", "El material ya está añadido.");
        return;
    } else if (result === BatchResult.COOKIE_LIMIT) {
        showAlert("alert-error", "El lote ha excedido su tamaño máximo.");
        return;
    }

    form.reset();
    renderStorageGroups(form);
    const elements = getImagePreviewElements(form.image);
    clearImageSelection(elements.input, elements.imgPreview, elements.removeFlag, elements.fileNameDisplay);

    // Mostrar mensaje de éxito.
    showAlert("alert-success", "Material añadido al lote.");
}

// Sube la imagen al servidor y devuelve la ruta temporal.
async function uploadTempImage(image) {
    const formData = new FormData();
    formData.append('image', image);

    try {
        const response = await fetch('/materials/upload-temp', {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.form._token.value
            }
        });

        if (!response.ok) {
            throw new Error(`Error HTTP ${response.status}`);
        }

        const data = await response.json();

        return data.tempPath;
    } catch (error) {
        console.error('Error en la subida:', error);
        return null;
    }
}

class CreateMaterialsBatchTableRenderer extends DataRenderer {
    #store;

    constructor(store) {
        super();
        this.#store = store;
    }

    render(batch) {
        const tbody = document.querySelector("#materials-batch-table tbody.dynamic-rows");
        tbody.replaceChildren();

        batch.forEach(material => {
            this.#buildRows(material).forEach(tr => tbody.appendChild(tr));
        });
    }

    // Una fila por almacén. Las celdas comunes (nombre, descripción, imagen y acción)
    // solo van en la primera fila y se extienden con rowspan.
    #buildRows(material) {
        const entries = Object.entries(material.storages);
        const span = entries.length;

        return entries.map(([storage, data], index) => {
            const tr = document.createElement("tr");
            const isFirst = index === 0;

            if (isFirst) {
                tr.appendChild(withRowSpan(createTextTd(material.name), span));
                tr.appendChild(withRowSpan(createTextTd(material.description), span));
            }

            tr.appendChild(createTextTd(displayName(storage, DisplayCategory.STORAGE)));
            tr.appendChild(createTextTd(data.units_use));
            tr.appendChild(createTextTd(data.min_units_use));
            tr.appendChild(createTextTd(data.cabinet_use));
            tr.appendChild(createTextTd(data.shelf_use));
            tr.appendChild(createTextTd(data.drawer_use));
            tr.appendChild(createTextTd(data.units_reserve));
            tr.appendChild(createTextTd(data.min_units_reserve));
            tr.appendChild(createTextTd(data.cabinet_reserve));
            tr.appendChild(createTextTd(data.shelf_reserve));

            if (isFirst) {
                tr.appendChild(withRowSpan(createPublicImageTd(material.temp_image_path), span));
                tr.appendChild(withRowSpan(createActionButtonTd({
                    action: () => this.#store.remove(material.id),
                    type: "icon",
                    content: "fa-trash",
                    dialogId: "delete-cd"
                }), span));
            }

            return tr;
        });
    }
}

class SubmitButtonToggler extends DataRenderer {
    #button;

    constructor(button) {
        super();
        this.#button = button;
    }

    render(batch) {
        this.#button.disabled = batch.length === 0;
    }
}

class VisibilityToggler extends DataRenderer {
    #viewToggler;
    #container;

    constructor(viewToggler, container) {
        super();
        this.#viewToggler = viewToggler;
        this.#container = container;
    }

    render(batch) {
        if (batch.length === 0) {
            this.#viewToggler.activate(0);
            this.#container.classList.add("hidden");
        } else {
            this.#container.classList.remove("hidden");
        }
    }
}

const store = new BatchStore("materialFormBatch");

const viewToggle = new ViewToggle([
    { button: document.getElementById("form-view-btn"), container: document.querySelector(".material-form") },
    { button: document.getElementById("batch-view-btn"), container: document.querySelector(".batch-section") }
]).init();

store.attach(
    new CreateMaterialsBatchTableRenderer(store),
    new SubmitButtonToggler(document.getElementById("btn-submit-create")),
    new VisibilityToggler(viewToggle, document.querySelector(".view-toggle"))
);

document.form.add.addEventListener("click", (event) => withSubmitLock(event.target, () => addMaterial()));

getClientFields(document.form, "storage").forEach(checkbox => {
    checkbox.addEventListener("change", () => {
        if (renderStorageGroups(document.form, checkbox))
            showAlert("alert-warning", "Debe haber al menos un almacén seleccionado.");
    });
});

renderStorageGroups(document.form);

hideLoader();