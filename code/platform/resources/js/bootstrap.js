// Carga dos módulos globais do Platform (enxuto — Alpine + axios + Flowbite).
// `helpers` ANTES do alpine: os componentes x-shared.* usam copyText/formatDate
// direto nas expressões, avaliadas no escopo global.
import './modules/axios';
import './modules/helpers';
// O cartão de anexos (<x-shared.attachments>): global como os helpers, porque o `x-data` do
// componente é uma expressão avaliada no escopo global. Também antes do alpine.
import './modules/attachments';
import 'flowbite';
import './modules/alpine';
