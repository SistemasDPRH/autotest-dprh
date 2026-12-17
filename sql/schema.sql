CREATE TABLE IF NOT EXISTS usuarios (
  id INT AUTO_INCREMENT PRIMARY KEY,
  usuario VARCHAR(40) NOT NULL UNIQUE,
  nombre VARCHAR(120) NOT NULL DEFAULT '',
  rol ENUM('admin','evaluado') NOT NULL,
  clave_hash VARCHAR(255) NOT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  expira_en DATETIME NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pruebas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  clave VARCHAR(50) NOT NULL UNIQUE,
  nombre VARCHAR(150) NOT NULL,
  categoria VARCHAR(60) NOT NULL DEFAULT '',
  instrucciones TEXT NULL,
  por_pagina INT NOT NULL DEFAULT 10,
  duracion_segundos INT NULL,
  permite_incompleto TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS reactivos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  prueba_id INT NOT NULL,
  numero INT NOT NULL,
  tipo ENUM('opcion_unica','texto','escala','ordenamiento','mas_menos','escala_grupo','campos','seleccion_multiple') NOT NULL,
  enunciado TEXT NOT NULL,
  config_json TEXT NULL,
  UNIQUE KEY uq_prueba_num (prueba_id, numero),
  FOREIGN KEY (prueba_id) REFERENCES pruebas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS opciones (
  id INT AUTO_INCREMENT PRIMARY KEY,
  reactivo_id INT NOT NULL,
  clave VARCHAR(20) NOT NULL,
  texto TEXT NOT NULL,
  orden INT NOT NULL,
  factor VARCHAR(10) NULL,
  FOREIGN KEY (reactivo_id) REFERENCES reactivos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS baterias (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(150) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS bateria_pruebas (
  bateria_id INT NOT NULL,
  prueba_id INT NOT NULL,
  orden INT NOT NULL DEFAULT 1,
  PRIMARY KEY (bateria_id, prueba_id),
  FOREIGN KEY (bateria_id) REFERENCES baterias(id) ON DELETE CASCADE,
  FOREIGN KEY (prueba_id) REFERENCES pruebas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asignaciones (
  id INT AUTO_INCREMENT PRIMARY KEY,
  usuario_id INT NOT NULL UNIQUE,
  bateria_id INT NOT NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
  FOREIGN KEY (bateria_id) REFERENCES baterias(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS respuestas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  asignacion_id INT NOT NULL,
  reactivo_id INT NOT NULL,
  valor TEXT NOT NULL,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_asig_reac (asignacion_id, reactivo_id),
  FOREIGN KEY (asignacion_id) REFERENCES asignaciones(id) ON DELETE CASCADE,
  FOREIGN KEY (reactivo_id) REFERENCES reactivos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pruebas_terminadas (
  asignacion_id INT NOT NULL,
  prueba_id INT NOT NULL,
  finalizada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (asignacion_id, prueba_id),
  FOREIGN KEY (asignacion_id) REFERENCES asignaciones(id) ON DELETE CASCADE,
  FOREIGN KEY (prueba_id) REFERENCES pruebas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pruebas_iniciadas (
  asignacion_id INT NOT NULL,
  prueba_id INT NOT NULL,
  iniciada_ts INT NOT NULL,
  PRIMARY KEY (asignacion_id, prueba_id),
  FOREIGN KEY (asignacion_id) REFERENCES asignaciones(id) ON DELETE CASCADE,
  FOREIGN KEY (prueba_id) REFERENCES pruebas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS intentos_login (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  usuario VARCHAR(40) NOT NULL,
  ts INT NOT NULL,
  INDEX idx_ip_ts (ip, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
